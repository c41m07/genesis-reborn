<?php

declare(strict_types=1);

namespace App\Service\Player;

use App\Entity\Player;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\HttpFoundation\Request;

final class PlayerTime
{
    public static function timezone(?Player $player): string
    {
        static $identifiers;
        $identifiers ??= array_flip(DateTimeZone::listIdentifiers());
        $zone = $player?->preferences['timezone'] ?? null;

        return is_string($zone) && isset($identifiers[$zone]) ? $zone : PreferencesService::DEFAULTS['timezone'];
    }

    public static function submitted(Request $request, Player $viewer, array $draft, array $fields, string $storageZone = 'UTC', array $original = []): array
    {
        // Les formulaires ouverts avant la mise à jour utilisaient le fuseau du service.
        $displayZone = $request->request->getString('time_basis');
        if ($displayZone === '') {
            return $draft;
        }

        if ($displayZone !== self::timezone($viewer)) {
            throw new \DomainException('Votre fuseau a changé. Vérifiez les heures affichées puis validez à nouveau.');
        }

        $canonical = self::convertFields($draft, $fields, $displayZone, $storageZone);
        // Une heure locale peut survenir deux fois lors du retour à l’heure d’hiver. En édition, préserver
        // l’instant et les secondes d’origine si le champ affiché est resté identique.
        foreach ($original as $field => $instant) {
            if ($instant instanceof DateTimeImmutable
                && $instant->setTimezone(new DateTimeZone($displayZone))->format('Y-m-d\TH:i') === ($draft[$field] ?? '')) {
                $canonical[$field] = $instant->setTimezone(new DateTimeZone($storageZone))->format('Y-m-d\TH:i:s');
            }
        }

        return $canonical;
    }

    /** Convertit les champs datetime-local à la frontière du formulaire, avant la validation métier. */
    public static function convertFields(array $draft, array $fields, string $from, string $to): array
    {
        foreach ($fields as $field) {
            $value = $draft[$field] ?? '';
            if ($value === '') {
                continue;
            }
            if (!is_string($value) || !preg_match('/^[1-9]\d{3}-\d\d-\d\dT\d\d:\d\d(?::\d\d)?$/D', $value)) {
                throw new \DomainException('Renseignez une date et une heure valides.');
            }
            $format = strlen($value) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i';
            $instant = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone($from));
            if (!$instant || $instant->format($format) !== $value) {
                throw new \DomainException('Cette date ou cette heure n’existe pas dans le fuseau '.$from.'.');
            }
            $draft[$field] = $instant->setTimezone(new DateTimeZone($to))->format($format);
        }

        return $draft;
    }
}
