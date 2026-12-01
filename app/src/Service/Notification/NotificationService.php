<?php
namespace App\Service\Notification;
use App\Entity\{PlayerUniverse,Notification,OutboxMessage};
use App\Manager\GameManager;
use Psr\Clock\ClockInterface;
final class NotificationService
{
    public function __construct(private GameManager $manager,private ClockInterface $clock) {}
    public static function topic(PlayerUniverse $m): string { return 'https://genesis-reborn.localhost/players/'.$m->id.'/events'; }
    // Called in the same transaction as the completed action.
    public function enqueue(PlayerUniverse $recipient,string $message,?string $journalKind=null): void
    {
        $this->enqueueMany([$recipient], $message, $journalKind);
    }

    /** @param list<PlayerUniverse> $recipients Destinataires autorisés par l’action en cours. */
    public function enqueueMany(array $recipients, string $message, ?string $journalKind = null): void
    {
        if ($journalKind !== null && !in_array($journalKind, JournalService::KINDS, true)) {
            throw new \InvalidArgumentException('Catégorie de journal inconnue.');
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
            $outbox->token = 'notification-'.$notification->id;
            $outbox->dueAt = $this->clock->now();
            $this->manager->save($outbox);
        }
    }
}
