<?php

declare(strict_types=1);

namespace App\Service\Voraclys;

final class VoraclysRules
{
    public const LATE_GAME_DEFAULTS = [
        'max_health' => 1_000_000_000,
        'breath_percent' => 10,
        'pursuit_hours' => 10,
    ];

    /** Bornes de saisie technique. Le barème effectif est choisi lors de chaque publication. */
    public const FIELDS = [
        'max_health' => ['Points de vie maximum', 1, 1000000000000],
        'breath_percent' => ['Souffle violet (% des vaisseaux de la classe visée)', 1, 100],
        'pursuit_hours' => ['Durée de la poursuite (heures)', 1, 720],
        'bite_hours' => ['Intervalle entre les morsures (heures)', 1, 720],
        'stock_percent' => ['Stocks dévorés (%)', 1, 100],
        'rebuild_hours' => ['Durée de reconstruction (heures)', 1, 720],
    ];

    /** Réglages complémentaires requis seulement si l’édition utilise l’effet. */
    public const EXTRA_FIELDS = [
        'defense_percent' => ['Défenses neutralisées (% des effectifs)', 1, 100],
        'parasite_metal_hour' => ['Métal absorbé par le parasite par heure', 1, 1000000000],
        'tribute_metal' => ['Tribut en métal', 1, 1000000000],
        'tribute_hours' => ['Répit après le tribut (heures)', 1, 720],
        'moult_health_per_unit' => ['Mue (PV gagnés par unité de matériau dévorée)', 1, 1000000],
        'cocoon_health' => ['Points de vie du cocon', 1, 1000000000000],
        'ration_percent' => ['Production de secours ou sous infestation (%)', 1, 99],
        'aid_materials' => ['Matériaux nécessaires pour financer un chantier entier', 1, 1000000000],
    ];

    private const REBUILD_COLONIES = ['ravaged', 'rationed', 'evacuated', 'infested'];

    /** Toutes les lignes d’une condition doivent être remplies. Une ligne accepte l’un des choix listés. */
    public const FIELD_CONDITIONS = [
        'stock_percent' => [['first' => ['plunder', 'hydrogen'], 'second' => ['debris']]],
        'defense_percent' => [['first' => ['walls'], 'second' => ['breach']]],
        'parasite_metal_hour' => [['first' => ['parasite']]],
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
        'plunder' => 'Voraclys dévore une part des matériaux en stock.',
        'hydrogen' => 'Il puise uniquement dans les réserves d’hydrogène.',
        'walls' => 'Une partie des défenses fixes est neutralisée.',
        'parasite' => 'Un parasite absorbe du métal au fil des heures.',
        'tribute' => 'La colonie peut livrer un tribut en métal pour retarder la prochaine morsure.',
        'mines' => 'La production de matériaux tombe à la moitié de son débit.',
        'breach' => 'Voraclys ouvre une brèche et neutralise une partie des défenses fixes.',
        'shipyard' => 'La livraison des vaisseaux en construction est suspendue. La file est conservée.',
        'debris' => 'Une partie des stocks devient inaccessible. La remise en état permet de la récupérer.',
        'mark' => 'Voraclys désigne une installation. Si la chasse échoue, elle est endommagée.',
        'feast' => 'Voraclys dévore les matériaux encore en stock.',
        'moult' => 'Il convertit les matériaux dévorés en points de vie. Une dernière bataille reste possible.',
        'core' => 'La production de la colonie cesse jusqu’à sa remise en état.',
        'breath' => 'Le dernier Souffle frappe la classe de vaisseaux engagés ayant la plus grande valeur totale.',
        'cocoon' => 'Un cocon reste en orbite. Les flottes peuvent le combattre après la dévoration.',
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
