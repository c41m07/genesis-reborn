<?php
namespace App\Controller;

use App\Entity\AdminAuditLog;
use App\Repository\CommandTransmissionRepository;
use App\Service\Admin\CommandTransmissions;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/transmissions')]
final class AdminCommandTransmissionController extends AbstractController
{
    #[Route('', name: 'app_admin_transmissions', methods: ['GET', 'POST'])]
    public function compose(Request $request, CommandTransmissionRepository $recipients, CommandTransmissions $service): Response
    {
        $scope = $request->query->getString('scope', 'all');
        if (!in_array($scope, ['all', 'single', 'centre'], true)) {
            throw $this->createNotFoundException();
        }
        $query = trim(mb_substr($request->query->getString('q'), 0, 40));
        $draft = $request->getSession()->get('command_transmission', []);
        $edit = isset($draft['actor']) && $draft['actor'] === $this->getUser()->id
            && $draft['key'] === $request->query->getString('edit') && $draft['scope'] === $scope;
        $content = $edit ? $draft['content'] : '';
        $targetId = $edit ? $draft['target'] : null;
        $status = 200;
        if ($request->isMethod('POST')) {
            $this->verifyToken($request, 'command_preview');
            $content = $request->request->getString('content');
            $targetId = $request->request->getInt('target');
            try {
                $draft = $service->preview($this->getUser(), $scope, $targetId, $content);
                $key = bin2hex(random_bytes(16));
                $request->getSession()->set('command_transmission', $draft + ['key' => $key, 'query' => $query]);
                return $this->redirectToRoute('app_admin_transmission_preview', ['key' => $key], 303);
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
                $status = 422;
            }
        }
        $centre = $recipients->centre();
        return $this->render('admin/transmissions.html.twig', [
            'scope' => $scope, 'centre' => $centre, 'q' => $query, 'content' => $content, 'targetId' => $targetId,
            'players' => $scope === 'all' ? [] : $recipients->search($query, $centre?->id),
        ], new Response(status: $status, headers: ['Cache-Control' => 'private, no-store']));
    }

    #[Route('/compte', name: 'app_admin_transmission_designate', methods: ['POST'])]
    public function designate(Request $request, CommandTransmissions $service): Response
    {
        $this->verifyToken($request, 'command_designate');
        try {
            $service->designate($this->getUser(), $request->request->getInt('target'), $request->request->getInt('previous'));
            $this->addFlash('success', 'Compte officiel désigné.');
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }
        return $this->redirectToRoute('app_admin_transmissions', [], 303);
    }

    #[Route('/apercu/{key}', name: 'app_admin_transmission_preview', requirements: ['key' => '[0-9a-f]{32}'], methods: ['GET', 'POST'])]
    public function preview(string $key, Request $request, CommandTransmissions $service, EntityManagerInterface $em): Response
    {
        $session = $request->getSession();
        if ($request->isMethod('POST')) {
            $this->verifyToken($request, 'command_send_'.$key);
        }
        $receipt = $em->getRepository(AdminAuditLog::class)->findOneBy(['actor' => $this->getUser(), 'operationKey' => $key]);
        $draft = $session->get('command_transmission', []);
        if (!$receipt && (($draft['key'] ?? null) !== $key || $draft['actor'] !== $this->getUser()->id)) {
            throw $this->createNotFoundException('Aperçu expiré.');
        }
        if ($request->isMethod('POST')) {
            if (!$receipt) {
                try {
                    $service->send($this->getUser(), $key, $draft);
                    $session->remove('command_transmission');
                } catch (\DomainException $error) {
                    $this->addFlash('error', $error->getMessage());
                    return $this->redirectToRoute('app_admin_transmissions', [
                        'scope' => $draft['scope'], 'q' => $draft['query'], 'edit' => $key,
                    ], 303);
                }
            }
            return $this->redirectToRoute('app_admin_transmission_preview', ['key' => $key], 303);
        }
        return $this->render('admin/transmission_preview.html.twig', ['draft' => $draft, 'receipt' => $receipt, 'key' => $key],
            new Response(headers: ['Cache-Control' => 'private, no-store']));
    }

    private function verifyToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
    }
}
