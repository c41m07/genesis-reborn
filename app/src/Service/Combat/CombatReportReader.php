<?php
namespace App\Service\Combat;

use App\Entity\CombatLog;
use App\Entity\PlayerUniverse;
use App\Repository\GameRepository;

final class CombatReportReader
{
    public function __construct(private GameRepository $repo) {}

    public function list(PlayerUniverse $membership): array
    {
        return $this->repo->combatLogsFor($membership);
    }

    public function findVisible(PlayerUniverse $membership, int $id): ?CombatLog
    {
        if (!$this->repo->combatReportVisible($membership, $id) || $this->repo->isReportRemoved($membership, 'combat', $id)) {
            return null;
        }

        return $this->repo->find(CombatLog::class, $id);
    }
}
