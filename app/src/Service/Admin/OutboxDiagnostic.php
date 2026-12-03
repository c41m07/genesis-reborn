<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\Entity\OutboxMessage;

/** Interprète une ligne d'outbox sans lire la cible ni déclencher son traitement. */
final class OutboxDiagnostic
{
    /** @return array{state: string, label: string, guidance: string, fleet_link: bool} */
    public static function describe(string $kind, bool $due): array
    {
        // Une nature inconnue est ignorée par le relais : ne jamais proposer
        // de la rejouer en la convertissant arbitrairement vers une autre nature.
        if ($kind !== 'notification' && !in_array($kind, OutboxMessage::EVENT_KINDS, true)) {
            return [
                'state' => 'unsupported',
                'label' => 'Examen humain requis',
                'guidance' => 'Nature non prise en charge : vérifier son origine et les journaux du relais. Aucune reprise proposée.',
                'fleet_link' => false,
            ];
        }

        if (!$due) {
            return [
                'state' => 'future',
                'label' => 'Échéance future',
                'guidance' => in_array($kind, OutboxMessage::HELD_UNTIL_DUE, true)
                    ? 'Le relais attend l’échéance avant de publier ce message.'
                    : 'La publication peut précéder l’échéance ; Messenger porte le délai des événements. La notification suit son circuit séparé.',
                'fleet_link' => in_array($kind, ['fleet', OutboxMessage::HALL_FLEET, OutboxMessage::NORTHPOL_FLEET], true),
            ];
        }

        return [
            'state' => 'due',
            'label' => 'Publication à vérifier',
            'guidance' => 'Comparer les signaux et journaux du relais concerné, puis contrôler le résultat métier. Une échéance atteinte ne prouve pas un échec.',
            'fleet_link' => in_array($kind, ['fleet', OutboxMessage::HALL_FLEET, OutboxMessage::NORTHPOL_FLEET], true),
        ];
    }
}
