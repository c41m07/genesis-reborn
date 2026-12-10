<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\AdminCapability;
use App\Service\Player\PlayerTime;
use App\Service\Operations\Failure\{FailedTransport, FailureInspection, FailureIntervention};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/exploitation/messages-en-echec')]
#[IsGranted('ROLE_ADMIN')]
#[IsGranted(AdminCapability::FAILED_TASKS)]
final class AdminFailedTaskController extends AbstractController
{
    #[Route('', name: 'app_admin_failed_tasks', methods: ['GET'])]
    public function index(Request $request, FailureInspection $inspection, FailedTransport $transport): Response
    {
        $filters = [];
        foreach (['status', 'type', 'source', 'reference', 'from', 'until'] as $name) {
            $filters[$name] = trim($request->query->getString($name));
            if (strlen($filters[$name]) > 100) {
                throw $this->createNotFoundException('Filtre trop long.');
            }
        }
        try {
            $counts = $transport->counts();
        } catch (\Throwable) {
            $counts = null;
        }
        $error = null;
        try {
            if ($filters['reference'] !== '' && !ctype_digit($filters['reference'])) {
                throw new \DomainException('La référence doit être numérique.');
            }
            $result = $inspection->page($filters, $request->query->getInt('page', 1), new \DateTimeZone(PlayerTime::timezone($this->getUser())));
        } catch (\DomainException $failure) {
            $error = $failure->getMessage();
            $result = null;
        } catch (\Doctrine\DBAL\Exception) {
            $error = 'Registre indisponible.';
            $result = null;
        }
        $response = $this->render('admin/failed_tasks.html.twig', [
            'result' => $result, 'counts' => $counts, 'filters' => $filters, 'error' => $error,
            'states' => FailureInspection::STATES, 'reasons' => FailureIntervention::REASONS,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }

    #[Route('/{id}/{action}', name: 'app_admin_failed_action', requirements: ['id' => '[1-9]\d*', 'action' => 'retry|resume|archive'], methods: ['POST'])]
    public function act(int $id, string $action, Request $request, FailureIntervention $intervention): Response
    {
        if (!$this->isCsrfTokenValid('failed_'.$action.'_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        try {
            $actor = $this->getUser()->id;
            $result = $action !== 'archive' ? $intervention->retry($id, $actor, $action === 'resume')
                : $intervention->archive($id, $actor, $request->request->getString('reason'), $request->request->getBoolean('confirmed'));
        } catch (\OutOfBoundsException) {
            throw $this->createNotFoundException('Message introuvable.');
        }
        $this->addFlash(in_array($result, ['Remis en file', 'Message archivé'], true) ? 'success' : 'error', $result);
        return $this->redirectToRoute('app_admin_failed_tasks', status: Response::HTTP_SEE_OTHER);
    }
}
