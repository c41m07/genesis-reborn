<?php
namespace App\Service\Fleet;

use App\Entity\{Fleet,PlayerTechnology,PlayerUniverse,Universe};
use App\Repository\GameRepository;
use App\Service\Guild\GuildCommandSortieDeparture;
use App\Service\Catalog\GameCatalog;

final class AttackDetection
{
    public function __construct(private GameRepository $repo,private GameCatalog $catalog) {}

    public const MISSIONS = ['attack', 'conquer', GuildCommandSortieDeparture::MISSION];

    public static function isAttackMission(string $mission): bool
    {
        return in_array($mission, self::MISSIONS, true);
    }

    public static function warningSeconds(int $level, int $travelSeconds): int
    {
        $travelSeconds = max(0, $travelSeconds);
        // Calculer les trois quarts en secondes entières, même pour le trajet
        // maximal utilisé pour afficher le préavis théorique dans le catalogue.
        $travelCap = intdiv($travelSeconds, 4) * 3 + intdiv(($travelSeconds % 4) * 3, 4);
        $secondsPerLevel = 300;

        // Au-delà de ce niveau, le préavis atteint déjà le plafond du trajet.
        $usefulLevel = min(max(0, $level), intdiv($travelCap, $secondsPerLevel));

        return min(1800 + $secondsPerLevel * $usefulLevel, $travelCap);
    }

    public function level(PlayerUniverse $member): int
    {
        return $this->levels([$member])[$member->id] ?? 0;
    }

    /** @param list<PlayerUniverse> $members @return array<int,int> */
    public function levels(array $members): array
    {
        $totals = [];
        if (!$members) {
            return $totals;
        }
        foreach ($this->repo->all(PlayerTechnology::class, ['playerUniverse' => $members, 'slug' => 'tactical_intelligence']) as $row) {
            if (in_array($row->tier, GameCatalog::TIERS, true)) {
                $id = $row->playerUniverse->id;
                $totals[$id] = ($totals[$id] ?? 0) + max(0, $row->level);
            }
        }
        return $totals;
    }

    public function maxLevels(Universe $universe): array
    {
        $definition=$this->catalog->getForUniverse($universe,'technologies','tactical_intelligence');$caps=[];
        foreach(GameCatalog::TIERS as $tier) $caps[$tier]=max(0,(int)($definition['effect']['tier_max_levels'][$tier]??$definition['max_level']??PHP_INT_MAX));
        return $caps;
    }

    public function detected(Fleet $fleet,\DateTimeImmutable $now,int $level): bool
    {
        if($fleet->status!=='traveling' || !self::isAttackMission($fleet->mission) || !$fleet->departureAt || !$fleet->arrivalAt
            || $fleet->departureAt>$now || $fleet->arrivalAt<=$fleet->departureAt) return false;
        return $now >= $this->visibleFrom($fleet, $level);
    }

    public function visibleFrom(Fleet $fleet, int $level): \DateTimeImmutable
    {
        $seconds=self::warningSeconds($level,$fleet->arrivalAt->getTimestamp()-$fleet->departureAt->getTimestamp());
        return $fleet->arrivalAt->modify('-'.$seconds.' seconds');
    }
}
