<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

final class VoraclysRules
{
    public const FLEET_ATTACK_NAMES = [
        'tail' => 'Fouet de queue',
        'fangs' => 'Morsure des crocs violets',
        'breath' => 'Souffle du Léviathan',
    ];

    /** Le nombre de coups et leur ordre sont figés avec les règles de chaque nouvelle apparition. */
    public const FLEET_ATTACKS = [
        'tail' => ['rounds' => [1, 4, 7, 10], 'hits' => 25],
        'fangs' => ['rounds' => [2, 5, 8], 'hits' => 12],
        'breath' => ['rounds' => [3, 6, 9], 'hits' => 1],
    ];

    public const PARASITE_RESOURCES = [
        'metal' => 'Métal', 'nano' => 'Nano', 'hydrogen' => 'Hydrogène',
        'antimatter' => 'Antimatière', 'electricity' => 'Électricité',
    ];
    public const COCOON_STOCK_EFFECT = 'À la ponte, le cocon absorbe tout le stock d’électricité et d’hydrogène de la colonie.';
    public const MAX_PARASITE_RATE = 1_000_000_000;

    public const LATE_GAME_DEFAULTS = [
        'max_health' => 1_000_000_000,
        'breath_percent' => 10,
        'pursuit_hours' => 10,
    ];

    /** Bornes de saisie technique. Le barème effectif est choisi lors de chaque publication. */
    public const FIELDS = [
        'max_health' => ['Points de vie maximum', 1, 1000000000000],
        'breath_percent' => [self::FLEET_ATTACK_NAMES['breath'].' (% des vaisseaux de la classe visée)', 1, 100],
        'pursuit_hours' => ['Durée de la poursuite (heures)', 1, 720],
        'bite_hours' => ['Intervalle entre les morsures (heures)', 1, 720],
        'stock_percent' => ['Stocks dévorés (%)', 1, 100],
        'rebuild_hours' => ['Durée de reconstruction (heures)', 1, 720],
    ];

    /** Réglages complémentaires requis seulement si l’édition utilise l’effet. */
    public const EXTRA_FIELDS = [
        'defense_percent' => ['Défenses neutralisées (% des effectifs)', 1, 100],
        'tribute_metal' => ['Tribut en métal', 1, 1000000000],
        'tribute_hours' => ['Répit après le tribut (heures)', 1, 720],
        'moult_health_per_unit' => ['Mue (PV gagnés par unité de ressource dévorée)', 1, 1000000],
        'cocoon_health' => ['Points de vie du cocon', 1, 1000000000000],
        'ration_percent' => ['Production de secours ou sous infestation (%)', 1, 99],
        'aid_materials' => ['Matériaux nécessaires pour financer un chantier entier', 1, 1000000000],
    ];

    private const REBUILD_COLONIES = ['ravaged', 'rationed', 'evacuated', 'infested'];

    /** Toutes les lignes d’une condition doivent être remplies. Une ligne accepte l’un des choix listés. */
    public const FIELD_CONDITIONS = [
        'stock_percent' => [['first' => ['plunder', 'hydrogen'], 'second' => ['debris']]],
        'defense_percent' => [['first' => ['walls'], 'second' => ['breach']]],
        'tribute_metal' => [['first' => ['tribute']]],
        'tribute_hours' => [['first' => ['tribute']]],
        'moult_health_per_unit' => [['third' => ['moult']]],
        'cocoon_health' => [['third' => ['cocoon']]],
        'ration_percent' => [['colony' => ['rationed', 'infested']]],
        'rebuild_hours' => [['colony' => self::REBUILD_COLONIES]],
        'aid_materials' => [['colony' => self::REBUILD_COLONIES], ['repair' => ['relief', 'works']]],
    ];

    public static function fieldsFor(array $choices): array
    {
        $fields = self::FIELDS + self::EXTRA_FIELDS;
        foreach (self::FIELD_CONDITIONS as $field => $conditions) {
            foreach ($conditions as $alternatives) {
                foreach ($alternatives as $choice => $options) {
                    if (in_array($choices[$choice] ?? null, $options, true)) {
                        continue 2;
                    }
                }
                unset($fields[$field]);
                break;
            }
        }
        return $fields;
    }

    public const CHOICES = [
        'first' => ['Première morsure', [
            'plunder' => 'Pillage des soutes', 'hydrogen' => 'Soif d’hydrogène', 'walls' => 'Frappe sur les remparts',
            'parasite' => 'Parasite violet', 'tribute' => 'Tribut',
        ]],
        'second' => ['Deuxième morsure', [
            'mines' => 'Crocs dans les mines', 'breach' => 'Brèche orbitale', 'shipyard' => 'Chant gravitationnel',
            'debris' => 'Rupture des dépôts', 'mark' => 'Acharnement',
        ]],
        'third' => ['Troisième morsure', [
            'feast' => 'Dernier festin', 'moult' => 'Mue du Léviathan', 'core' => 'Fracture du noyau',
            'breath' => 'Dévoration orbitale', 'cocoon' => 'Cocon de Voraclys',
        ]],
        'colony' => ['Sort de la colonie', [
            'scarred' => 'Monde balafré', 'ravaged' => 'Monde ravagé', 'rationed' => 'Colonie sous rationnement',
            'evacuated' => 'Évacuation orbitale', 'infested' => 'Monde infesté',
        ]],
        'repair' => ['Remise en état', [
            'free' => 'Reconstruction gratuite', 'gradual' => 'Reprise progressive', 'relief' => 'Pont humanitaire',
            'works' => 'Chantier de guilde', 'recapture' => 'Reconquête en deux étapes',
        ]],
    ];

    public const DESCRIPTIONS = [
        'plunder' => 'Dévore le pourcentage « Stocks dévorés » de chaque réserve de métal, de nano, d’hydrogène et d’antimatière.',
        'hydrogen' => 'Dévore le pourcentage « Stocks dévorés » de la seule réserve d’hydrogène.',
        'walls' => 'Neutralise le pourcentage de défenses choisi dans chaque modèle et chaque rang, arrondi à l’unité supérieure. Les défenses sont rendues à la remise en état.',
        'parasite' => 'À chaque heure entière, le parasite prélève le débit choisi pour chacune des réserves visées, dans la limite de son stock.',
        'tribute' => 'Après la première morsure, le propriétaire peut payer une seule fois le tribut en métal. Le paiement repousse la deuxième morsure de la durée de répit choisie.',
        'mines' => 'Limite à 50 % la production de métal, de nano, d’hydrogène et d’antimatière. La production électrique reste disponible.',
        'breach' => 'À la deuxième morsure, neutralise le pourcentage choisi des défenses encore actives de chaque modèle et rang, arrondi à l’unité supérieure. Elles sont rendues à la remise en état.',
        'shipyard' => 'Suspend les livraisons du chantier spatial. Les vaisseaux déjà en file seront livrés après la réouverture.',
        'debris' => 'Transforme le pourcentage « Stocks dévorés » de chaque matériau en débris. Ils sont restitués à la remise en état. Le surplus reste récupérable quand les entrepôts ont de la place.',
        'mark' => 'Marque le type de bâtiment producteur dont une installation a le niveau le plus élevé. À la troisième morsure, sa production tombe à zéro jusqu’à la remise en état.',
        'feast' => 'Dévore 100 % du métal, du nano, de l’hydrogène et de l’antimatière encore en stock.',
        'moult' => 'Récupère les PV fixés par unité de ressource déjà dévorée, dans la limite de ses PV maximum. Les défenseurs disposent de dix minutes pour le vaincre avant la dévoration.',
        'core' => 'Arrête toute la production de la colonie, électricité comprise. La reprise dépend du sort de la colonie et de sa reconstruction.',
        'breath' => 'Frappe une dernière fois la classe de vaisseaux engagés ayant la plus grande valeur totale. Le pourcentage de Souffle choisi est détruit, arrondi au vaisseau supérieur.',
        'cocoon' => 'Laisse en orbite un cocon avec les PV fixés pour cette apparition. Après la dévoration, les flottes peuvent le détruire pour libérer la colonie.',
        'scarred' => 'La colonie reste fonctionnelle et conserve une cicatrice visible.',
        'ravaged' => 'La production cesse. La colonie garde son propriétaire et peut recevoir des convois.',
        'rationed' => 'Une fraction de la production reste disponible pendant la reconstruction.',
        'evacuated' => 'Les installations au sol sont à l’arrêt. La colonie reste accessible aux secours.',
        'infested' => 'La présence du cocon perturbe la production.',
        'free' => 'Le propriétaire peut lancer la reconstruction même si les entrepôts sont vides.',
        'gradual' => 'Le propriétaire choisit l’ordre de remise en service des productions.',
        'relief' => 'Les livraisons de matériaux accélèrent le rétablissement de la colonie.',
        'works' => 'Le propriétaire peut mener le chantier seul ou recevoir l’aide de sa guilde.',
        'recapture' => 'Les flottes doivent détruire le cocon avant que le propriétaire puisse réactiver la colonie.',
    ];

    public static function fromInput(mixed $input): array
    {
        $rules = [];
        foreach (self::fieldsFor(is_array($input) ? $input : []) as $key => [$label, $min, $max]) {
            $value = filter_var(is_array($input) ? ($input[$key] ?? null) : null, FILTER_VALIDATE_INT);
            if ($value === false || $value < $min || $value > $max) {
                throw new \DomainException(sprintf('%s — choisissez un entier entre %d et %d.', $label, $min, $max));
            }
            $rules[$key] = $value;
        }
        foreach (self::CHOICES as $key => [$label, $options]) {
            $value = $input[$key] ?? null;
            if (!is_string($value) || !isset($options[$value])) {
                throw new \DomainException($label.' — choisissez une option.');
            }
            $rules[$key] = $value;
        }
        if ($rules['first'] === 'parasite') {
            $rates = [];
            foreach (self::PARASITE_RESOURCES as $resource => $label) {
                $key = 'parasite_'.$resource.'_hour';
                $value = $input[$key] ?? '';
                if ($value === '') {
                    continue;
                }
                $rate = filter_var($value, FILTER_VALIDATE_INT);
                if ($rate === false || $rate < 0 || $rate > self::MAX_PARASITE_RATE) {
                    throw new \DomainException(sprintf('%s — choisissez un débit entier entre 0 et %d par heure.', $label, self::MAX_PARASITE_RATE));
                }
                if ($rate > 0) {
                    $rates[$key] = $rate;
                }
            }
            if ($rates === []) {
                throw new \DomainException('Parasite violet — indiquez un débit positif pour au moins une réserve.');
            }
            $rules += $rates;
        }
        if ($rules['third'] === 'core' && in_array($rules['colony'], ['scarred', 'rationed'], true)) {
            throw new \DomainException('Fracture du noyau arrête la production. Choisissez un sort compatible ou changez la troisième morsure.');
        }
        if ($rules['third'] !== 'cocoon' && ($rules['colony'] === 'infested' || $rules['repair'] === 'recapture')) {
            throw new \DomainException('Monde infesté et Reconquête en deux étapes nécessitent la troisième morsure Cocon de Voraclys.');
        }
        if ($rules['third'] === 'cocoon' && $rules['colony'] === 'scarred') {
            throw new \DomainException('Un monde balafré redevient fonctionnel dès le départ. Changez ce sort ou la morsure qui laisse un cocon.');
        }
        return $rules;
    }
}
