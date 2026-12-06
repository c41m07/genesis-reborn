<?php
declare(strict_types=1);

namespace App\Service\Combat;

use App\Entity\{Fleet, PlayerUniverse};
use App\Repository\AttackCommitmentRepository;
use App\Service\Player\{PlayerProtection, PlayerTime, RelationResolver};
use Psr\Clock\ClockInterface;

final readonly class AttackQuota
{
    private const PERSONAL = 3;
    private const GUILD = 6;

    public function __construct(private AttackCommitmentRepository $entries, private RelationResolver $relations,
        private PlayerProtection $protection, private ClockInterface $clock) {}

    public function forPilot(PlayerUniverse $pilot, ?PlayerUniverse $target): ?array
    {
        if (!$target?->isPlayerControlled()) {
            return null;
        }
        return $this->forSelection($pilot, $target, $this->relations->guild($pilot)?->id, [$pilot->id => 1]);
    }

    /**
     * @param array<int,int> $required Nombre de flottes sélectionnées par pilote.
     * @return array{personal:?int,guild:?int}|null Places disponibles avant cette sélection, visibles par le lecteur.
     */
    public function forSelection(PlayerUniverse $viewer, PlayerUniverse $target, ?int $guild, array $required): ?array
    {
        if ($this->protection->suspendedForInactivity($target)) {
            return null;
        }

        $occupied = $this->entries->occupied($target, array_keys($required), $guild, $this->clock->now());
        $byPilot = $byGuild = [];
        foreach ($occupied as $entry) {
            $byPilot[$entry['attacker_id']][] = $entry['impact'];
            if ($guild !== null && (int) $entry['guild_id'] === $guild) {
                $byGuild[] = $entry['impact'];
            }
        }
        $personal = null;
        foreach ($required as $id => $count) {
            $impacts = $byPilot[$id] ?? [];
            if ($id === $viewer->id) {
                $personal = $this->remaining($impacts, self::PERSONAL, $count, 'commandant', $viewer);
            } elseif (count($impacts) + $count > self::PERSONAL) {
                throw new \DomainException('Le quota personnel d’un pilote empêche cette sélection.');
            }
        }
        $guildRemaining = $guild === null ? null : $this->remaining($byGuild, self::GUILD, array_sum($required), 'guilde', $viewer);
        return ['personal' => $personal, 'guild' => $guildRemaining];
    }

    private function remaining(array $impacts, int $limit, int $required, string $scope, PlayerUniverse $viewer): int
    {
        if ($required > $limit) {
            throw new \DomainException("Cette sélection dépasse le plafond de $limit attaques par $scope contre ce joueur.");
        }
        $remaining = $limit - count($impacts);
        if ($remaining < $required) {
            $impact = new \DateTimeImmutable($impacts[$required - $remaining - 1], new \DateTimeZone('UTC'));
            $release = $impact->modify('+24 hours')->setTimezone(new \DateTimeZone(PlayerTime::timezone($viewer->player)));
            $availability = $release <= $this->clock->now()
                ? 'Une arrivée attend encore son traitement.'
                : 'Disponibilité estimée le '.$release->format('d/m/Y à H:i:s T').'.';
            throw new \DomainException("Quota par $scope contre ce joueur : $remaining sur $limit disponibles. ".$availability);
        }
        return $remaining;
    }

    /** L’arrivée et le changement de statut sont validés dans la même transaction. */
    public function recordImpactLocked(Fleet $fleet): bool
    {
        return $this->entries->arrive($fleet);
    }

    /** La réservation appartient à la transaction de l’envoi, après vérification de toute la sélection. */
    public function reserveLocked(Fleet $fleet, PlayerUniverse $target, ?int $guildId = null): void
    {
        $this->entries->reserve($fleet, $target, $guildId ?? $this->relations->guild($fleet->playerUniverse)?->id, !$this->protection->suspendedForInactivity($target));
    }
}
