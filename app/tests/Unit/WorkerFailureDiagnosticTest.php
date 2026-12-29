<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Command\OperationsCheckCommand;
use App\Message\FleetArrived;
use App\Message\PlayerCombatSimulationDue;
use App\Service\Admin\AdminOperationsService;
use App\Service\Operations\AlertEvaluator;
use App\Service\Operations\AlertNotifier;
use App\Service\Operations\WorkerFailureDiagnostic;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Mime\Email;

final class WorkerFailureDiagnosticTest extends TestCase
{
    private string $directory;
    private MockClock $clock;
    private WorkerFailureDiagnostic $diagnostic;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/genesis-worker-failure-'.bin2hex(random_bytes(8));
        $this->clock = new MockClock('2030-01-01T10:00:00+02:00');
        $this->diagnostic = new WorkerFailureDiagnostic($this->directory, $this->clock, new Filesystem(), new NullLogger());
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    private function fleetFailure(): WorkerMessageFailedEvent
    {
        $envelope = new Envelope(new FleetArrived(123456, 'SYNTHETIC_PRIVATE'), [new RedeliveryStamp(5)]);
        $error = new HandlerFailedException($envelope, [new \TypeError('SYNTHETIC_PRIVATE')]);
        return new WorkerMessageFailedEvent($envelope, 'async', $error);
    }

    public function testRetryIsIgnoredAndEachWorkerHasItsOwnRecentObservation(): void
    {
        $event = $this->fleetFailure();
        $event->setForRetry();
        $this->diagnostic->record($event);
        self::assertSame([], $this->diagnostic->recent());

        $this->diagnostic->record($this->fleetFailure());
        $raw = file_get_contents($this->directory.'/worker.last-failure.json');
        self::assertStringNotContainsString('SYNTHETIC_PRIVATE', $raw);
        self::assertStringNotContainsString('123456', $raw);

        $this->clock->sleep(3600);
        $this->diagnostic->record(new WorkerMessageFailedEvent(
            new Envelope(new PlayerCombatSimulationDue(2, 'SYNTHETIC_PRIVATE')), 'combat_simulation', new \RuntimeException(),
        ));
        self::assertCount(2, $this->diagnostic->recent());
        $this->clock->sleep(23 * 3600 + 1);
        self::assertCount(1, $this->diagnostic->recent());
        self::assertStringContainsString('simulation-worker — simulation de combat', $this->diagnostic->recent()[0]);
        file_put_contents($this->directory.'/simulation-worker.last-failure.json', 'unreadable');
        self::assertSame([], $this->diagnostic->recent());
    }

    public function testCheckSendsHistoricalFallbackThenDetailedReminderAndRecovery(): void
    {
        $db = $this->createStub(Connection::class);
        $db->method('fetchOne')->willReturnCallback(static fn (string $sql): int => $sql === 'SELECT 1' ? 1 : 0);
        $db->method('fetchAllAssociative')->willReturn([]);
        $db->method('fetchAssociative')->willReturn(['total' => 0, 'unscheduled' => 0, 'overdue' => 0, 'exhausted' => 0]);

        $failed = $this->createMockForIntersectionOfInterfaces([ReceiverInterface::class, MessageCountAwareInterface::class]);
        $failed->expects(self::exactly(4))->method('getMessageCount')->willReturn(6, 6, 6, 0);
        $failed->expects(self::never())->method('get');
        $mails = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::exactly(3))->method('send')->willReturnCallback(static function (Email $mail) use (&$mails): void {
            $mails[] = $mail;
        });
        $notifier = new AlertNotifier($mailer, $this->clock, $this->directory, true, 'ops@example.test', 'app@example.test', 'https://game.example.test');
        $command = new CommandTester(new OperationsCheckCommand(
            new AdminOperationsService($db, $this->clock, $this->directory), new AlertEvaluator(), $notifier, $failed, $this->diagnostic,
        ));
        $run = function () use ($command): int {
            $rows = [];
            foreach (['worker', 'simulation-worker', 'relay', 'notifier'] as $name) {
                touch($this->directory.'/'.$name.'.heartbeat', $this->clock->now()->getTimestamp());
                $rows[] = ['Service' => $name, 'State' => 'running'];
            }
            $command->setInputs([json_encode($rows, JSON_THROW_ON_ERROR)]);
            return $command->execute(['--processes-stdin' => true, '--send' => true]);
        };

        mkdir($this->directory);
        self::assertSame(1, $run());
        self::assertStringContainsString('Tâches en échec', $mails[0]->getSubject());
        self::assertStringContainsString('6 message(s)', $mails[0]->getTextBody());
        self::assertStringContainsString('Aucun détail récent disponible', $mails[0]->getTextBody());
        self::assertStringContainsString('worker : dernier signal il y a 0 secondes', $mails[0]->getTextBody());
        self::assertStringContainsString('logs --timestamps --tail=100 worker simulation-worker', $mails[0]->getTextBody());
        $this->clock->sleep(90);
        $this->diagnostic->record($this->fleetFailure());
        self::assertSame(1, $run());
        self::assertCount(1, $mails);
        $this->clock->sleep(3510);
        self::assertSame(1, $run());
        self::assertStringContainsString('Rappel', $mails[1]->getSubject());
        self::assertStringContainsString('depuis le 2030-01-01 08:00:00 UTC', $mails[1]->getTextBody());
        self::assertStringContainsString('08:01:30 UTC — worker — arrivée de flotte — type de donnée incompatible (relances : 5)', $mails[1]->getTextBody());
        self::assertStringNotContainsString('SYNTHETIC_PRIVATE', $mails[1]->getTextBody());
        self::assertSame(0, $run());
        self::assertStringContainsString('Rétablissement', $mails[2]->getSubject());
        self::assertStringNotContainsString('arrivée de flotte', $mails[2]->getTextBody());
    }
}
