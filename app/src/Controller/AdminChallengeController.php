<?php
namespace App\Controller;

use App\Entity\{AdminAuditLog, BoostEvent, Player, Universe};
use App\Service\Admin\{AdminEventPlanner, PublishedChallengeEditor};
use App\Service\Event\ChallengeQueryService;
use App\Service\Player\PlayerTime;
use App\Service\Catalog\GameCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AdminChallengeController extends AbstractController
{
    #[Route('/admin/defis',name:'app_admin_challenges',methods:['GET'])]
    public function index(Request $request,EntityManagerInterface $em,ChallengeQueryService $query): Response
    {
        $universe=$request->query->get('universe','')==='' ? 0 : $request->query->getInt('universe');
        return $this->render('admin/challenges.html.twig',$query->search($universe,(string)$request->query->get('status',''),$request->query->getInt('page',1),$request->query->getBoolean('archived'))+['universes'=>$em->getRepository(Universe::class)->findBy([],['name'=>'ASC'])]);
    }

    #[Route('/admin/defis/{id}',name:'app_admin_challenge',requirements:['id'=>'\d+'],methods:['GET'])]
    public function show(int $id,Request $request,EntityManagerInterface $em,ChallengeQueryService $query,GameCatalog $catalog,ClockInterface $clock,PublishedChallengeEditor $editor): Response
    {
        $event=$em->find(BoostEvent::class,$id);if (!$event) throw $this->createNotFoundException();
        $entry=new AdminAuditLog();$entry->actor=$this->getUser();$entry->action='admin_challenge_view';$entry->targetType='boost_event';$entry->targetId=$id;$entry->createdAt=$clock->now();$em->persist($entry);$em->flush();
        return $this->renderChallenge($event, $request, $query, $catalog, $editor);
    }

    #[Route('/admin/defis/{id}/modifier', name: 'app_admin_challenge_edit_published', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function editPublished(
        int $id, Request $request, EntityManagerInterface $em, ChallengeQueryService $query, GameCatalog $catalog, PublishedChallengeEditor $editor,
    ): Response {
        if (!$this->isCsrfTokenValid('admin_challenge_edit_'.$id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }
        $event = $em->find(BoostEvent::class, $id);
        if (!$event instanceof BoostEvent) {
            throw $this->createNotFoundException();
        }
        $actor = $this->getUser();
        if (!$actor instanceof Player || !$editor->canEdit($event)) {
            throw $this->createAccessDeniedException('Cette occurrence n’est plus modifiable.');
        }

        $draft = [
            'name' => $request->request->getString('name'),
            'description' => $request->request->getString('description'),
            'ends_at' => $request->request->getString('ends_at'),
            'reason' => $request->request->getString('reason'),
            'revision' => $request->request->getString('edit_revision'),
        ];
        try {
            if ($request->request->getString('time_basis') === '') {
                throw new \DomainException('Rouvrez le formulaire pour afficher les heures dans votre fuseau.');
            }
            $canonical = PlayerTime::submitted($request, $actor, $draft, ['ends_at'], original: ['ends_at' => $event->endsAt]);
            $modified = $editor->edit($actor, $event, $draft['revision'], $draft['name'], $draft['description'],
                $canonical['ends_at'], $draft['reason'], $request->request->getBoolean('confirmed'));
            $this->addFlash('success', $modified ? 'Occurrence modifiée.' : 'L’occurrence est inchangée.');

            return $this->redirectToRoute('app_admin_challenge', ['id' => $id], Response::HTTP_SEE_OTHER);
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());

            return $this->renderChallenge($event, $request, $query, $catalog, $editor, $draft, Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    private function renderChallenge(
        BoostEvent $event, Request $request, ChallengeQueryService $query, GameCatalog $catalog, PublishedChallengeEditor $editor,
        array $draft = [], int $status = Response::HTTP_OK,
    ): Response {
        $challenge = $query->view($event);
        $canExtend = $editor->canExtend($event);
        $zone = new \DateTimeZone(PlayerTime::timezone($this->getUser()));
        $draft += [
            'name' => $challenge['name'],
            'description' => $challenge['description'],
            'ends_at' => $canExtend ? $event->endsAt->setTimezone($zone)->format('Y-m-d\TH:i') : '',
            'reason' => '',
            'revision' => $editor->revision($event),
        ];

        return $this->render('admin/challenge.html.twig', [
            'challenge' => $challenge,
            'contributors' => $query->contributors($event, $request->query->getInt('page', 1)),
            'resources' => $catalog->rules()['resources'],
            'published_edit' => $editor->canEdit($event) ? $draft : null,
            'can_extend' => $canExtend,
        ], new Response(status: $status));
    }

    #[Route('/admin/defis/{id}/annuler',name:'app_admin_challenge_cancel',requirements:['id'=>'\d+'],methods:['POST'])]
    public function cancel(int $id,Request $request,EntityManagerInterface $em,AdminEventPlanner $planner): Response
    {
        if (!$this->isCsrfTokenValid('admin_challenge_cancel_'.$id,$request->request->get('_token'))) throw $this->createAccessDeniedException('Formulaire expiré.');
        $event=$em->find(BoostEvent::class,$id);if (!$event) throw $this->createNotFoundException();
        try {
            if (!$request->request->getBoolean('confirmed')) throw new \DomainException('Confirmez explicitement l’annulation du défi.');
            $planner->cancelChallenge($this->getUser(),$event,(string)$request->request->get('reason'));$this->addFlash('success','Défi et annonce annulés. Les objets déjà gagnés sont conservés.');
        } catch (\DomainException $error) { $this->addFlash('error',$error->getMessage()); }
        return $this->redirectToRoute('app_admin_challenge',['id'=>$id]);
    }
    #[Route('/admin/defis/{id}/retirer',name:'app_admin_challenge_remove',requirements:['id'=>'\d+'],methods:['POST'])]
    public function remove(int $id,Request $request,EntityManagerInterface $em,\App\Service\Admin\AdminEventRemovalService $removal): Response
    {
        if (!$this->isCsrfTokenValid('admin_challenge_remove_'.$id,$request->request->get('_token'))) throw $this->createAccessDeniedException('Formulaire expiré.');
        $event=$em->find(BoostEvent::class,$id);if (!$event) throw $this->createNotFoundException();
        try {
            if (!$request->request->getBoolean('confirmed')) throw new \DomainException('Confirmez explicitement la suppression.');
            $deleted=$removal->remove($this->getUser(),$event,(string)$request->request->get('reason'));
            $this->addFlash('success',$deleted?'Défi et annonce supprimés.':'Défi retiré des listes courantes. Contributions et récompenses conservées.');
        } catch (\DomainException $error) { $this->addFlash('error',$error->getMessage()); }
        return $this->redirectToRoute('app_admin_challenges');
    }

}
