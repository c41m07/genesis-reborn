<?php
namespace App\Service\Player;

use App\Entity\{Guild,PlayerUniverse,SocialMessage,SocialMessageImage};
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Service\Catalog\GameCatalog;
use App\Service\Notification\NotificationService;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class SocialMessageService
{
    public function __construct(
        private GameRepository $repo,
        private GameManager $manager,
        private RelationResolver $relations,
        private GameCatalog $catalog,
        private NotificationService $notifications,
        private ClockInterface $clock,
        private EmpireActivityService $activity,
        #[Autowire(service: 'limiter.social_message')] private RateLimiterFactory $messageLimiter,
    ) {}

    public function sendPrivate(PlayerUniverse $sender, int $recipientId, string $content, ?string $submissionId = null, ?string $image = null): void
    {
        $this->manager->transaction(function () use ($sender, $recipientId, $content, $submissionId, $image): void {
            $this->lockUniverse($sender);
            $recipient = $this->repo->find(PlayerUniverse::class, $recipientId);
            if (!$recipient || !$recipient->isPlayerControlled() || $recipient->universe->id !== $sender->universe->id || $recipient->id === $sender->id) {
                throw new \DomainException('Destinataire inaccessible dans cet univers.');
            }
            $content = $this->validateContent($content, $image !== null);
            if ($this->alreadySubmitted($sender, $submissionId, $content, $recipient, null, $image)) return;
            $this->consumeRateLimit($sender);

            $this->recordPrivateMessages($sender, [$recipient], $content, $submissionId, $image);
        });
    }

    /** @param list<PlayerUniverse> $recipients Participations du même univers vérifiées dans la transaction en cours. */
    public function recordPrivateMessages(PlayerUniverse $sender, array $recipients, string $content, ?string $submissionId = null, ?string $image = null): void
    {
        foreach ($recipients as $recipient) {
            $message = new SocialMessage();
            $message->sender = $sender;
            $message->recipient = $recipient;
            $message->content = $content;
            $message->contentFormat = 'markdown';
            $message->submissionId = $submissionId;
            $message->createdAt = $this->clock->now();
            $this->saveMessage($message, $image);
        }
        $this->notifications->enqueueMany($recipients, 'Nouveau message privé de ' . $sender->player->username . '.');
    }

    public function sendGlobal(PlayerUniverse $sender, string $content, ?string $submissionId = null, ?string $image = null): void
    {
        $this->manager->transaction(function () use ($sender, $content, $submissionId, $image): void {
            $this->lockUniverse($sender);
            $content = $this->validateContent($content, $image !== null);
            if ($this->alreadySubmitted($sender, $submissionId, $content, null, null, $image)) return;
            $this->consumeRateLimit($sender);

            $message = new SocialMessage();
            $message->sender = $sender;
            $message->content = $content;
            $message->contentFormat = 'markdown';
            $message->submissionId = $submissionId;
            $message->createdAt = $this->clock->now();
            $this->saveMessage($message, $image);
        });
    }

    public function globalConversation(PlayerUniverse $viewer): array
    {
        return $this->manager->transaction(function () use ($viewer): array {
            $this->lockUniverse($viewer);
            return $this->repo->globalConversation($viewer->universe);
        });
    }

    public function sendGuild(PlayerUniverse $sender, string $content, ?string $submissionId = null, ?string $image = null, ?int $expectedGuildId = null): void
    {
        $this->manager->transaction(function () use ($sender, $content, $submissionId, $image, $expectedGuildId): void {
            $this->lockUniverse($sender);
            if (!$this->catalog->forUniverse($sender->universe)['features']['guilds_enabled']) {
                throw new \DomainException('Les guildes sont désactivées dans cet univers.');
            }
            $guild = $this->relations->guild($sender);
            if (!$guild || $guild->universe->id !== $sender->universe->id) {
                throw new \DomainException('Rejoignez une guilde pour écrire dans son canal.');
            }
            if ($expectedGuildId !== null && $guild->id !== $expectedGuildId) {
                throw new \DomainException('Votre guilde a changé. Rouvrez le canal avant d’envoyer ce message.');
            }
            $content = $this->validateContent($content, $image !== null);
            if ($this->alreadySubmitted($sender, $submissionId, $content, null, $guild, $image)) return;
            $this->consumeRateLimit($sender);

            $message = new SocialMessage();
            $message->sender = $sender;
            $message->guild = $guild;
            $message->content = $content;
            $message->contentFormat = 'markdown';
            $message->submissionId = $submissionId;
            $message->createdAt = $this->clock->now();
            $this->saveMessage($message, $image);
            foreach ($this->repo->all(\App\Entity\GuildMember::class, ['guild' => $guild]) as $member) {
                if ($member->playerUniverse->id !== $sender->id) {
                    $this->notifications->enqueue($member->playerUniverse, 'Nouveau message dans la guilde ' . $guild->name . '.');
                }
            }
        });
    }

    public function privateConversation(PlayerUniverse $viewer, int $peerId): array
    {
        $peer = $this->repo->find(PlayerUniverse::class, $peerId);
        if (!$peer || $peer->id === $viewer->id || $peer->universe->id !== $viewer->universe->id) {
            throw new \DomainException('Conversation inaccessible dans cet univers.');
        }

        return $this->manager->transaction(function () use ($viewer, $peer): array {
            $this->lockUniverse($viewer);
            $conversation = $this->repo->privateConversation($viewer, $peer);
            $readAt = $this->clock->now();
            foreach ($conversation as $message) {
                if ($message->recipient?->id === $viewer->id && $message->readAt === null) {
                    $message->readAt = $readAt;
                }
            }
            return $conversation;
        });
    }

    public function guildConversation(PlayerUniverse $viewer, Guild $guild): array
    {
        if ($guild->universe->id !== $viewer->universe->id || $this->relations->guild($viewer)?->id !== $guild->id) {
            throw new \DomainException('Vous ne pouvez pas lire ce canal de guilde.');
        }

        return $this->manager->transaction(function () use ($viewer, $guild): array {
            $this->lockUniverse($viewer);
            if ($this->relations->guild($viewer)?->id !== $guild->id) {
                throw new \DomainException('Vous ne pouvez pas lire ce canal de guilde.');
            }
            $conversation = $this->repo->guildConversation($guild);
            $this->manager->lock($viewer->player);
            $key = $this->guildReadKey($viewer, $guild);
            $viewer->player->preferences[$key] = max((int) ($viewer->player->preferences[$key] ?? 0), ...array_merge([0], array_map(static fn (SocialMessage $message): int => $message->id, $conversation)));
            return $conversation;
        });
    }

    public function unreadPrivateCount(PlayerUniverse $viewer): int
    {
        return $this->repo->unreadPrivateMessageCount($viewer);
    }

    public function unreadGuildCount(PlayerUniverse $viewer): int
    {
        return $this->guildInbox($viewer)['unread'];
    }

    /** @return array{member: ?\App\Entity\GuildMember, unread: int} */
    public function guildInbox(PlayerUniverse $viewer): array
    {
        $member = $this->relations->guildMembership($viewer);
        $guild = $member?->guild;
        $unread = $guild ? $this->repo->unreadGuildMessageCount($viewer, $guild, (int) ($viewer->player->preferences[$this->guildReadKey($viewer, $guild)] ?? 0)) : 0;

        return ['member' => $member, 'unread' => $unread];
    }

    private function guildReadKey(PlayerUniverse $viewer, Guild $guild): string
    {
        return 'guild_read_' . $viewer->id . '_' . $guild->id;
    }

    private function lockUniverse(PlayerUniverse $membership): void
    {
        $this->manager->lock($membership);
        $this->activity->assertCanControl($membership);
        $this->manager->lock($membership->universe);
        if (!$membership->universe->isAccessible($this->clock->now())) {
            throw new \DomainException('Univers inaccessible.');
        }
    }

    private function saveMessage(SocialMessage $message, ?string $image): void
    {
        $this->manager->save($message);
        if ($image !== null) {
            $message->imageDigest = hash('sha256', $image);
            $attachment = new SocialMessageImage();
            $attachment->message = $message;
            $attachment->encoded = base64_encode($image);
            $this->manager->save($attachment);
        }
    }

    public function validateContent(string $content, bool $hasImage = false): string
    {
        if (!mb_check_encoding($content, 'UTF-8')) throw new \DomainException('Le message contient des caractères invalides.');
        $content = trim($content);
        $length = mb_strlen($content);
        if (($length < 1 && !$hasImage) || $length > 2000) {
            throw new \DomainException('Un message doit contenir entre 1 et 2 000 caractères.');
        }

        return $content;
    }

    private function alreadySubmitted(PlayerUniverse $sender, ?string $id, string $content, ?PlayerUniverse $recipient, ?Guild $guild, ?string $image): bool
    {
        if ($id === null) return false;
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $id)) {
            throw new \DomainException('Formulaire expiré. Ouvrez de nouveau la conversation.');
        }
        $previous = $this->repo->one(SocialMessage::class, ['sender' => $sender, 'submissionId' => $id]);
        if (!$previous) return false;
        if ($previous->imageDigest !== ($image === null ? null : hash('sha256', $image))
            || $previous->content !== $content || $previous->recipient?->id !== $recipient?->id || $previous->guild?->id !== $guild?->id) {
            throw new \DomainException('Ce formulaire a déjà servi à un autre envoi. Ouvrez de nouveau la conversation.');
        }
        return true;
    }

    private function consumeRateLimit(PlayerUniverse $membership): void
    {
        $limit = $this->messageLimiter->create('player-' . $membership->player->id)->consume();
        if (!$limit->isAccepted()) {
            throw new \DomainException('Limite atteinte : attendez avant d’envoyer un nouveau message.');
        }
    }
}
