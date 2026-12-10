<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;

final readonly class LegacyFailureQueue
{
    public const NAME = 'genesis_v2_failed';

    public function __construct(#[Autowire('%env(MESSENGER_TRANSPORT_DSN)%')] #[\SensitiveParameter] private string $dsn) {}

    /** Canal dédié. Une déclaration passive ne crée jamais la file historique. */
    public function connect(): \AMQPQueue
    {
        $connection = Connection::fromDsn($this->dsn, ['auto_setup' => false]);
        $queue = new \AMQPQueue($connection->channel());
        $queue->setName(self::NAME);
        $queue->setFlags(\AMQP_PASSIVE);
        return $queue;
    }
}
