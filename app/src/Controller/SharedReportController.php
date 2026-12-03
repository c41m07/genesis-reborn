<?php
declare(strict_types=1);

namespace App\Controller;

use App\Entity\Player;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use App\Service\Report\ReportShare;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SharedReportController
{
    #[Route('/r/{key}', name: 'app_report_shared', requirements: ['key' => '[a-f0-9]{64}'], methods: ['GET'])]
    public function __invoke(string $key, ReportShare $shares, #[CurrentUser] ?Player $viewer): Response
    {
        return $shares->read($key, $viewer);
    }
}
