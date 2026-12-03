<?php

namespace App\Controller;

use App\Service\Admin\AdminDatabaseBackup;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminBackupController extends AbstractController
{
    #[Route('/admin/sauvegardes', name: 'app_admin_backups', methods: ['GET', 'POST'])]
    public function index(Request $request, AdminDatabaseBackup $backups): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_database_backup', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            if ($backups->request($this->getUser(), $request->request->getString('ticket'))) {
                $this->addFlash('success', 'Demande de sauvegarde enregistrée.');
            } else {
                $this->addFlash('error', 'La demande a changé ou le service est indisponible. Consultez son état avant de réessayer.');
            }
            return $this->redirectToRoute('app_admin_backups', status: Response::HTTP_SEE_OTHER);
        }

        $response = $this->render('admin/backups.html.twig', ['backup' => $backups->overview()]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
