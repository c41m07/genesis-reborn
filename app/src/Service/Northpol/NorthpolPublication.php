<?php

declare(strict_types=1);

namespace App\Service\Northpol;

use App\Entity\{AdminAuditLog, NorthpolEdition, NorthpolWave, Player, Universe};
use App\Manager\GameManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/** Rend visible une édition complète seulement après avoir armé ses douze vagues. */
final readonly class NorthpolPublication
{
    public function __construct(
        private EntityManagerInterface $em,
        private GameManager $manager,
        private NorthpolWaveWork $waves,
        private NorthpolRewardsWork $rewards,
        private ClockInterface $clock,
        private NorthpolPublicationAvailability $availability,
    ) {}

    /**
     * Les plans et lots sont fournis par le serveur ; ne pas passer le contenu d'un formulaire brut.
     *
     * @param array<int,array{raiders:list<array<string,mixed>>,modifiers:array<string,array<string,int|float>>,rounds:int,seed:int,recharge:float,minimumDamage:float}>|(\Closure(Universe): array) $plans
     * @param array<int,array{resources?:array<string,int>,ships?:array<string,array<string,int>>}>|array{mode:string} $packages
     */
    public function publish(Player $actor, NorthpolEdition $edition, array|\Closure $plans, array $packages, ?string $expectedCalendar = null): bool
    {
        if ($actor->id === null || $edition->id === null) {
            throw new \DomainException('Administrateur ou édition Northpol introuvable.');
        }

        return $this->manager->transaction(function () use ($actor, $edition, $plans, $packages, $expectedCalendar): bool {
            // Le verrou d'univers sérialise les publications concurrentes,
            // y compris celles d'éditions distinctes qui se chevauchent.
            $this->manager->lockCurrent($actor);
            if ($actor->lockedAt !== null || !in_array('ROLE_ADMIN', $actor->getRoles(), true)) {
                throw new \DomainException('La publication de Northpol est réservée à l’administration.');
            }
            $universe = $edition->universe;
            $this->manager->lockCurrent($universe);
            $this->manager->lockCurrent($edition);
            if ($edition->publishedAt !== null) {
                return false;
            }

            if (!$this->availability->isEnabled($universe)) {
                throw new \DomainException('La publication de Northpol est désactivée dans cet univers.');
            }
            if ($expectedCalendar !== null && $edition->calendarVersion() !== $expectedCalendar) {
                throw new \DomainException('Le calendrier a changé. Vérifiez la nouvelle date avant de publier.');
            }
            if ($packages === NorthpolPirateWaves::REWARD && !$edition->hasDailySchedule()) {
                throw new \DomainException('Choisissez une journée pour les douze vagues avant de publier.');
            }

            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
            $destination = $edition->destinationSystem;
            if ($destination === null) {
                throw new \DomainException('Le brouillon Northpol doit avoir une destination.');
            }
            $this->manager->lockCurrent($destination);
            if ($destination->galaxy->universe->id !== $universe->id
                || $now >= $edition->startsAt || !$universe->isAccessible($edition->startsAt)
                || !$universe->isAccessible($edition->deliveryAt)) {
                throw new \DomainException('La destination, la date ou l’univers de l’édition a changé.');
            }
            $overlap = $this->em->getConnection()->fetchOne(
                'SELECT id FROM northpol_edition WHERE universe_id = ? AND id <> ? AND published_at IS NOT NULL
                 AND starts_at <= ? AND delivery_at >= ? LIMIT 1',
                [$universe->id, $edition->id, $edition->deliveryAt->format('Y-m-d H:i:s'), $edition->startsAt->format('Y-m-d H:i:s')],
            );
            if ($overlap !== false) {
                throw new \DomainException('Une édition Northpol publiée occupe déjà ce créneau dans cet univers.');
            }

            // Figer le catalogue courant après le verrou d’univers et le contrôle de rejeu.
            if ($plans instanceof \Closure) {
                $plans = $plans($universe);
            }
            $waves = $this->em->getRepository(NorthpolWave::class)->findBy(['edition' => $edition], ['waveNumber' => 'ASC']);
            if (count($waves) !== NorthpolSchedule::WAVE_COUNT || count($plans) !== NorthpolSchedule::WAVE_COUNT) {
                throw new \DomainException('Il faut douze vagues et douze plans pour publier Northpol.');
            }

            // Les transactions des services métier restent dans cette transaction :
            // aucun travail ne peut être publié seul si une vague ou un lot est invalide.
            foreach ($waves as $index => $wave) {
                $number = $index + 1;
                if ($packages === NorthpolPirateWaves::REWARD
                    && ($wave->startsAt != $edition->startsAt->modify('+'.($index * 2).' hours')
                        || ($number === NorthpolSchedule::WAVE_COUNT && $wave->endsAt != $edition->dispatchAt))) {
                    throw new \DomainException('Replanifiez la journée pour espacer les douze vagues de deux heures.');
                }
                if ($wave->waveNumber !== $number || !isset($plans[$number]) || $wave->endsAt > $edition->dispatchAt
                    || !$this->waves->schedule($wave, ...$plans[$number])) {
                    throw new \DomainException('Une vague Northpol manque ou est déjà programmée.');
                }
            }
            if (!$this->rewards->configure($edition, $packages, [])) {
                throw new \DomainException('Le barème Northpol est déjà configuré.');
            }

            $edition->publishedAt = $now;
            $audit = new AdminAuditLog();
            $audit->actor = $actor;
            $audit->action = 'northpol_edition_published';
            $audit->targetType = 'northpol_edition';
            $audit->targetId = $edition->id;
            $audit->createdAt = $now;
            $audit->details = ['universe' => $universe->id, 'system' => $destination->id];
            $this->manager->save($audit);

            return true;
        });
    }
}
