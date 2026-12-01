<?php
namespace App\Service\Admin;

use App\Entity\{AdminAuditLog, CommandCentre, Player, PlayerUniverse};
use App\Manager\GameManager;
use App\Repository\CommandTransmissionRepository;
use App\Service\Player\SocialMessageService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class CommandTransmissions
{
    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private EditorialActions $actions,
        private CommandTransmissionRepository $recipients,
        private SocialMessageService $messages,
        private ClockInterface $clock,
    ) {}

    public function designate(Player $actor, int $accountId, int $previousId): void
    {
        $this->manager->transaction(function () use ($actor, $accountId, $previousId): void {
            // La première désignation crée le point de verrouillage commun aux administrateurs.
            $this->em->getConnection()->executeStatement('INSERT INTO command_centre (id) VALUES (?) ON DUPLICATE KEY UPDATE id = id', [CommandCentre::ID]);
            $setting = $this->em->find(CommandCentre::class, CommandCentre::ID);
            $this->manager->lockCurrent($setting);
            $this->actions->authorizeLocked($actor);
            $account = $this->em->find(Player::class, $accountId);
            if (!$account) {
                throw new \DomainException('Compte introuvable.');
            }
            $this->manager->lockCurrent($account);
            if ($account->lockedAt !== null || ($setting->player?->id ?? 0) !== $previousId) {
                throw new \DomainException('Compte indisponible ou désignation modifiée. Vérifiez le compte actuel.');
            }
            $setting->player = $account;
            $this->actions->log($actor, 'command_centre_designated', 'player', $accountId, ['previous_id' => $previousId ?: null]);
        });
    }

    public function preview(Player $actor, string $scope, int $targetId, string $content): array
    {
        $centre = $this->recipients->centre();
        if (!$centre || $centre->lockedAt !== null) {
            throw new \DomainException('Désignez un compte officiel actif.');
        }
        if (!in_array($scope, ['all', 'single'], true)) {
            throw new \DomainException('Choisissez la portée de la transmission.');
        }
        $target = $scope === 'single' ? $this->em->find(Player::class, $targetId) : null;
        if ($scope === 'single' && (!$target || $target->id === $centre->id)) {
            throw new \DomainException('Sélectionnez un destinataire dans les résultats.');
        }
        $content = $this->messages->validateContent($content);
        $audience = $this->recipients->audience($centre->id, $target?->id, $this->clock->now(), false);
        return [
            'actor' => $actor->id, 'sender' => $centre->id, 'sender_name' => $centre->username,
            'scope' => $scope, 'target' => $target?->id, 'target_name' => $target?->username,
            'content' => $content, 'reachable' => count($audience['mailboxes']), 'unreachable' => $audience['unreachable'],
            'signature' => $this->signature($audience),
        ];
    }

    public function send(Player $actor, string $key, array $draft): int
    {
        return $this->manager->transaction(function () use ($actor, $key, $draft): int {
            // Deux administrateurs peuvent être eux-mêmes destinataires. Sérialiser d’abord sur le Centre.
            $setting = $this->em->getReference(CommandCentre::class, CommandCentre::ID);
            $this->manager->lockCurrent($setting);
            $this->actions->authorizeLocked($actor);
            if ($actor->id !== $draft['actor']) {
                throw new \DomainException('Cet aperçu appartient à un autre administrateur.');
            }
            // Le reçu est validé dans la même transaction que les MP, notifications et entrées d’outbox.
            $receipt = $this->em->getRepository(AdminAuditLog::class)->findOneBy(['actor' => $actor, 'operationKey' => $key]);
            if ($receipt) {
                return $receipt->details['sent'];
            }
            $centre = $setting->player;
            if (!$centre || $centre->id !== $draft['sender']) {
                throw new \DomainException('Le compte officiel a changé. Vérifiez un nouvel aperçu.');
            }
            $this->manager->lockCurrent($centre);
            if ($centre->lockedAt !== null || $centre->username !== $draft['sender_name']) {
                throw new \DomainException('L’expéditeur a changé. Vérifiez un nouvel aperçu.');
            }
            $audience = $this->recipients->audience($centre->id, $draft['target'], $this->clock->now(), true);
            if (!$audience['mailboxes'] || $this->signature($audience) !== $draft['signature']) {
                throw new \DomainException('Les destinataires ont changé ou sont injoignables. Vérifiez un nouvel aperçu.');
            }
            $bySender = [];
            foreach ($audience['mailboxes'] as [$senderId, $recipientId]) {
                $bySender[$senderId][] = $this->em->getReference(PlayerUniverse::class, $recipientId);
            }
            foreach ($bySender as $senderId => $recipients) {
                $sender = $this->em->getReference(PlayerUniverse::class, $senderId);
                $this->messages->recordPrivateMessages($sender, $recipients, $draft['content']);
            }
            $sent = count($audience['mailboxes']);
            $this->actions->log($actor, 'command_transmission_sent', 'player', $centre->id, [
                'scope' => $draft['scope'], 'target_id' => $draft['target'], 'sent' => $sent, 'unreachable' => $audience['unreachable'],
            ], $key);
            return $sent;
        });
    }

    private function signature(array $audience): string
    {
        return hash('sha256', json_encode($audience, JSON_THROW_ON_ERROR));
    }
}
