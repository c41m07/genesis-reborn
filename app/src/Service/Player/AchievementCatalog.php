<?php

declare(strict_types=1);

namespace App\Service\Player;

final class AchievementCatalog
{
    public const ALPHA = 'achievement_alpha';
    public const SPECIAL = ['slot' => 'title', 'label' => 'AlphaTesteur', 'description' => 'A rejoint l’univers AlphaTest.'];

    public const TRACKS = [
        'exploration' => ['Cartographie', 'Systèmes distincts découverts en mission d’exploration', [1 => 'Éclaireur', 5 => 'Navigateur', 15 => 'Cartographe', 30 => 'Cartographe de la Spirale']],
        'colonies' => ['Colonisation', 'Planètes distinctes fondées par colonisation', [1 => 'Pionnier', 2 => 'Bâtisseur de mondes', 3 => 'Gouverneur stellaire', 5 => 'Fondateur de constellation']],
        'research' => ['Recherche', 'Niveaux de recherche achevés, tous rangs confondus', [5 => 'Chercheur', 20 => 'Théoricien', 50 => 'Savant de l’empire', 100 => 'Visionnaire']],
        'freight' => ['Logistique', 'Unités de fret déchargées entre vos propres colonies', [10000 => 'Convoyeur', 100000 => 'Intendant', 1000000 => 'Maître du ravitaillement', 10000000 => 'Grand logisticien']],
        'trade' => ['Commerce', 'Acheteurs distincts servis sur le marché des joueurs', [1 => 'Marchand', 3 => 'Négociant', 5 => 'Libre-marchand', 10 => 'Prince marchand']],
        'spy' => ['Espionnage', 'Planètes distinctes espionnées sans détection', [1 => 'Observateur', 5 => 'Agent de renseignement', 15 => 'Infiltrateur', 30 => 'Ombre du secteur']],
        'defense' => ['Défense alliée', 'Combats remportés en défendant la colonie d’un autre commandant', [1 => 'Ailier', 3 => 'Sentinelle', 7 => 'Bouclier allié', 15 => 'Rempart des empires']],
        'hall' => ['Ravitaillement de guilde', 'Jours distincts de livraison de matériaux au Hall (heure de Paris)', [1 => 'Soutien du Hall', 7 => 'Quartier-maître', 15 => 'Pilier de la guilde', 30 => 'Grand intendant du Hall']],
    ];

    public static function code(string $track, int $threshold): string
    {
        return 'achievement_'.$track.'_'.$threshold;
    }

    public static function titles(): array
    {
        $titles = [self::ALPHA => self::SPECIAL];
        foreach (self::TRACKS as $track => [, $objective, $tiers]) {
            foreach ($tiers as $threshold => $label) {
                $titles[self::code($track, $threshold)] = [
                    'slot' => 'title', 'label' => $label,
                    'description' => $objective.' : '.number_format($threshold, 0, ',', ' ').'.',
                ];
            }
        }
        return $titles;
    }
}
