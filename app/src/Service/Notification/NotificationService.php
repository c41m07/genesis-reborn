<?php
namespace App\Service\Notification;
use App\Entity\{PlayerUniverse,Notification,OutboxMessage};
use App\Manager\GameManager;
use App\Service\Report\ReportReception;
use Psr\Clock\ClockInterface;
final class NotificationService
{
    public function __construct(private GameManager $manager,private ClockInterface $clock) {}
    public static function topic(PlayerUniverse $m): string { return 'https://genesis-reborn.localhost/players/'.$m->id.'/events'; }
    // Called in the same transaction as the completed action.
    public function enqueue(PlayerUniverse $recipient,string $message,?string $journalKind=null, ?string $reportCategory=null): void
    {
        $this->enqueueMany([$recipient], $message, $journalKind, $reportCategory);
    }

    /** @param list<PlayerUniverse> $recipients Destinataires autorisés par l’action en cours. */
    public function enqueueMany(array $recipients, string $message, ?string $journalKind = null, ?string $reportCategory = null): void
    {
        if ($journalKind !== null && !in_array($journalKind, JournalService::KINDS, true)) {
            throw new \InvalidArgumentException('Catégorie de journal inconnue.');
        }
        if ($reportCategory !== null && !isset(ReportReception::LABELS[$reportCategory])) {
            throw new \InvalidArgumentException('Catégorie de réception inconnue.');
        }
        $notifications = [];
        foreach ($recipients as $recipient) {
            $notification = new Notification();
            $notification->journalKind = $journalKind;
            $notification->recipient = $recipient;
            $notification->message = $message;
            $notification->createdAt = $this->clock->now();
            $this->manager->save($notification);
            $notifications[] = $notification;
        }
        // L’outbox référence l’identifiant attribué par MariaDB. Un flush suffit pour toute la liste.
        $this->manager->flush();
        foreach ($notifications as $notification) {
            $outbox = new OutboxMessage();
            $outbox->kind = 'notification';
            $outbox->targetId = $notification->id;
            // L’identifiant de livraison Mercure reste celui de la notification ; seul le toast est optionnel.
            $outbox->token = $reportCategory === null
                ? 'notification-'.$notification->id
                : ReportReception::notificationToken($reportCategory, $notification->id);
            $outbox->dueAt = $this->clock->now();
            $this->manager->save($outbox);
        }
    }
}
