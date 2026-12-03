<?php

declare(strict_types=1);

namespace App\Service\Player;

use App\Entity\{Player, PlayerUniverse, ProfileCosmetic, Universe};
use App\Manager\GameManager;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ProfileCosmetics
{
    public const PIRATE_HUNTER_TITLE = 'amateur_pirate_hunter';

    public const CONFIRMED_PIRATE_HUNTER_TITLE = 'confirmed_pirate_hunter';
    public const SENIOR_PIRATE_HUNTER_TITLE = 'senior_pirate_hunter';

    public const VORACLYS_TITLES = [
        'voraclys_fangbreaker' => ['slot' => 'title', 'label' => 'Brise-croc de Voraclys',
            'description' => 'A initié une chasse victorieuse et infligé des dégâts à Voraclys.'],
        'voraclys_last_guard' => ['slot' => 'title', 'label' => 'Garde du dernier rempart',
            'description' => 'A infligé des dégâts en défendant une colonie sauvée de Voraclys.'],
    ];

    public const MAX_TITLES = 2;

    public const DEFINITIONS = [
        self::PIRATE_HUNTER_TITLE => ['slot' => 'title', 'label' => 'Chasseur de Pirate amateur'],
        self::CONFIRMED_PIRATE_HUNTER_TITLE => ['slot' => 'title', 'label' => 'Chasseur de pirate confirmé'],
        self::SENIOR_PIRATE_HUNTER_TITLE => ['slot' => 'title', 'label' => 'Chasseur de pirate sénior'],
        'guardian_of_stars' => ['slot' => 'title', 'label' => 'Gardien des étoiles'],
        'polar_night' => ['slot' => 'banner', 'label' => 'Nuit polaire'],
    ];

    public function __construct(private GameManager $manager, private EntityManagerInterface $em, private \App\Repository\EditorialRepository $library) {}

    public function definitions(): array
    {
        $definitions = self::DEFINITIONS;
        foreach (['title','banner'] as $slot) {
            foreach ($this->library->published($slot, null) as $code => $content) {
                $definitions[$code] = ['slot'=>$slot] + $content;
            }
        }
        return array_diff_key($definitions, self::VORACLYS_TITLES);
    }

    private function forCodes(array $codes): array
    {
        $automatic = self::VORACLYS_TITLES + AchievementCatalog::titles();
        $builtIn = self::DEFINITIONS + $automatic;
        return array_diff($codes, array_keys($builtIn)) ? $automatic + $this->definitions() : $builtIn;
    }

    /** @param list<string> $codes Le compte est déjà verrouillé par l’appelant. */
    public function grantLocked(Player $player, array $codes, \DateTimeImmutable $at): void
    {
        $definitions = $this->forCodes($codes);
        $automatic = self::VORACLYS_TITLES + AchievementCatalog::titles();
        foreach (array_unique($codes) as $code) {
            if (!isset($definitions[$code]) || isset($automatic[$code])) {
                throw new \DomainException('Cosmétique inconnu.');
            }
            $this->insertLocked($player, $code, $at, in_array($code, [self::PIRATE_HUNTER_TITLE, self::CONFIRMED_PIRATE_HUNTER_TITLE, self::SENIOR_PIRATE_HUNTER_TITLE], true));
        }
    }

    /** Le droit de chasse possède une entrée distincte des récompenses éditoriales. */
    public function grantVoraclysTitleLocked(Player $player, bool $initiator, \DateTimeImmutable $at): void
    {
        $this->insertLocked($player, $initiator ? 'voraclys_fangbreaker' : 'voraclys_last_guard', $at, true);
    }

    private function insertLocked(Player $player, string $code, \DateTimeImmutable $at, bool $unread): void
    {
        $this->em->getConnection()->executeStatement(
            'INSERT INTO profile_cosmetic (player_id, code, awarded_at, equipped, achievement_unread) VALUES (?, ?, ?, 0, ?)
             ON DUPLICATE KEY UPDATE code = VALUES(code)',
            [$player->id, $code, $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), (int) $unread],
        );
    }

    /** @return array<string, array{slot:string,label:string,equipped:bool}> */
    public function owned(Player $player): array
    {
        $cosmetics = [];
        $rows = $this->em->getRepository(ProfileCosmetic::class)->findBy(['player' => $player], ['id' => 'ASC']);
        $definitions = $this->forCodes(array_column($rows,'code'));
        foreach ($rows as $row) {
            if (isset($definitions[$row->code])) {
                $cosmetics[$row->code] = $definitions[$row->code] + ['equipped' => $row->equipped];
            }
        }

        return $cosmetics;
    }

    /** @return array{titles?:list<string>,banner?:string} Uniquement ce que le commandant a choisi d’équiper. */
    public function display(Player $player): array
    {
        $equipped = array_filter($this->owned($player), static fn(array $item): bool => $item['equipped']);

        return self::publicLabels(array_keys($equipped), $equipped);
    }

    /**
     * @param list<int> $membershipIds
     * @return array<int,array{titles?:list<string>,banner?:string}> Apparences publiques des empires visibles sur la page.
     */
    public function forLeaderboard(Universe $universe, array $membershipIds): array
    {
        if ($membershipIds === []) {
            return [];
        }

        $rows = $this->em->createQueryBuilder()
            ->select('m.id AS membershipId', 'c.code')
            ->from(PlayerUniverse::class, 'm')
            ->innerJoin(ProfileCosmetic::class, 'c', 'WITH', 'c.player = m.player')
            ->where('m.universe = :universe AND m.forgottenAt IS NULL AND m.id IN (:ids)')
            ->andWhere('c.equipped = true')
            ->setParameter('universe', $universe)
            ->setParameter('ids', $membershipIds)
            ->orderBy('c.id', 'ASC')
            ->getQuery()->getArrayResult();

        $codesByMember = [];
        foreach ($rows as $row) {
            $codesByMember[$row['membershipId']][] = $row['code'];
        }

        $definitions = $this->forCodes(array_column($rows, 'code'));
        return array_map(static fn(array $codes): array => self::publicLabels($codes,$definitions), $codesByMember);
    }

    /**
     * @param list<string> $codes
     * @return array{titles?:list<string>,banner?:string}
     */
    private static function publicLabels(array $codes, array $definitions): array
    {
        $result = [];
        foreach ($codes as $code) {
            $item = $definitions[$code] ?? null;
            if (!$item) continue;
            if ($item['slot'] === 'title') {
                if (isset($item['color'])) $result['colors'][count($result['titles'] ?? [])] = $item['color'];
                if (isset($item['description'])) $result['descriptions'][count($result['titles'] ?? [])] = $item['description'];
                $result['titles'][] = $item['label'];
            } else {
                $result['banner'] = $item['label'];
                if (isset($item['art'])) $result['bannerArt'] = $item;
            }
        }

        return $result;
    }

    /** @param list<string> $codes */
    public function equip(Player $player, array $codes): void
    {
        $this->manager->transaction(function () use ($player, $codes): void {
            $this->manager->lockCurrent($player);
            if ($player->lockedAt !== null) {
                throw new \DomainException('Ce compte ne peut pas être personnalisé.');
            }
            $owned = $this->owned($player);
            $selected = [];
            $slotCounts = ['title' => 0, 'banner' => 0];
            foreach ($codes as $code) {
                if (!is_string($code) || !isset($owned[$code]) || isset($selected[$code])) {
                    throw new \DomainException('Cet élément n’est pas disponible pour votre profil.');
                }
                $selected[$code] = true;
                ++$slotCounts[$owned[$code]['slot']];
            }
            if ($slotCounts['title'] > self::MAX_TITLES || $slotCounts['banner'] > 1) {
                throw new \DomainException(sprintf('Choisissez au maximum %d titres et une bannière.', self::MAX_TITLES));
            }
            foreach ($this->em->getRepository(ProfileCosmetic::class)->findBy(['player' => $player]) as $row) {
                if (isset($owned[$row->code])) {
                    $row->equipped = isset($selected[$row->code]);
                }
            }
        });
    }
}
