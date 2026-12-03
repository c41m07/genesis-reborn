<?php

namespace App\Service\Admin;

use App\Service\Catalog\GameCatalog;
use App\Repository\AdminReadRepository;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminAuditExport
{
    public function __construct(private AdminReadRepository $reads, private GameCatalog $catalog) {}

    public function response(array $filters, string $timezone = 'UTC'): StreamedResponse
    {
        $zone = new \DateTimeZone($timezone);
        $exportDay = (new \DateTimeImmutable('now', $zone))->format('Y-m-d');

        return new StreamedResponse(function () use ($filters, $timezone, $zone): void {
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['Date ('.$timezone.')', 'Administrateur', 'Action', 'Cible', 'Détails'], ';', '"', '', "\r\n");
            foreach ($this->reads->auditExport($filters) as $row) {
                $cells = [\DateTimeImmutable::createFromInterface($row['createdAt'])->setTimezone($zone)->format('d/m/Y H:i:s'), $row['actorName'] ?? 'Compte supprimé',
                    AdminDisplayLabels::action($row['action']), AdminDisplayLabels::target($row['targetType']).' #'.$row['targetId'], AdminDisplayLabels::details($row['details'], $this->catalog, $timezone)];
                fputcsv($stream, array_map(self::cell(...), $cells), ';', '"', '', "\r\n");
            }
            fclose($stream);
        }, 200, ['Content-Type'=>'text/csv; charset=UTF-8', 'Cache-Control'=>'private, no-store',
            'Content-Disposition'=>'attachment; filename="genesis-admin-journal-'.$exportDay.'.csv"']);
    }

    private static function cell(string $value): string
    {
        // Préfixer les caractères de formule pour que le tableur conserve ces cellules en texte.
        $value = trim(preg_replace('/\R/u', ' ', $value));
        return preg_match('/^[=+\-@]/u', $value) ? "'".$value : $value;
    }
}
