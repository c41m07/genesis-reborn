<?php
declare(strict_types=1);

namespace App\Controller;

use App\Entity\MessageReport;
use App\Service\Admin\AdminService;
use App\Repository\SocialMessageImageRepository;
use App\Service\Universe\UniverseContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class SocialMessageImageController extends AbstractController
{
    #[Route('/messages/{id}/image', name: 'app_message_image', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id, UniverseContext $context, SocialMessageImageRepository $images): Response
    {
        return $this->image($images->forViewer($id, $context->membership()));
    }

    #[IsGranted('ROLE_ADMIN')]
    #[Route('/admin/moderation/{id}/image', name: 'app_admin_report_image', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function reported(MessageReport $report, SocialMessageImageRepository $images, AdminService $admin): Response
    {
        $response = $this->image($images->forOpenReport($report->id));
        $admin->recordReportViews($this->getUser(), [$report]);
        return $response;
    }

    private function image(string|false $encoded): Response
    {
        if ($encoded === false) {
            throw $this->createNotFoundException();
        }

        return new Response(base64_decode($encoded), 200, [
            'Content-Type' => 'image/webp',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
