<?php
namespace App\Controller;

use App\Service\Player\PlayerTime;

use App\Service\Report\ReportShare;

use App\Entity\CombatLog;
use App\Repository\ReportNoticeRepository;
use App\Service\Combat\CombatReportReader;
use App\Service\Combat\CombatReportIdentities;
use App\Service\Combat\CombatReportPresenter;
use App\Service\Catalog\GameCatalog;
use App\Service\Universe\UniverseContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class CombatReportController extends AbstractController
{
    #[Route('/rapports', name: 'app_combat_reports', methods: ['GET'])]
    public function index(Request $request, UniverseContext $context, \App\Service\Combat\ReportArchiveService $archives, ReportNoticeRepository $notices): Response
    {
        $membership = $context->membership();
        $filter = $request->query->getString('type', 'all');
        if (!in_array($filter, ['all', 'combat', 'economy', 'espionage', 'diplomatic'], true)) $filter = 'all';
        $view = $request->query->getString('view');
        $archived = $view === 'archives';
        $filed = $view === 'filtered';
        $error=null;$status=200;
        try {
            $criteria=new \App\Service\Search\SearchCriteria($request->query->all(),PlayerTime::timezone($membership->player));
            $data=$archives->page($membership,$filter,$archived,$request->query->getInt('page',1),$criteria,$filed);
        } catch(\DomainException $e) {
            $error=$e->getMessage();$status=422;$criteria=null;$data=['entries'=>[],'report_count'=>0,'page'=>1,'pages'=>1];
        }
        $data['unread_report_keys'] = $notices->unreadKeys($membership, array_column($data['entries'], 'key'));
        return $this->render('combat/reports.html.twig', $data + ['membership'=>$membership, 'filter'=>$filter, 'archived'=>$archived,'filed'=>$filed,'criteria'=>$criteria?->values ?? \App\Service\Search\SearchCriteria::formValues($request->query->all()),'search_filters'=>$criteria?->url() ?? [],'search_error'=>$error],new Response(status:$status));
    }

    #[Route('/rapports/archives', name: 'app_report_archive_change', methods: ['POST'])]
    public function archive(Request $request, UniverseContext $context, \App\Service\Combat\ReportArchiveService $archives, ReportNoticeRepository $notices, \Psr\Clock\ClockInterface $clock): Response
    {
        if (!$this->isCsrfTokenValid('report_archive', $request->request->get('_token'))) throw $this->createAccessDeniedException('Formulaire expiré.');
        $member = $context->membership();
        $filter = $request->request->getString('type', 'all');
        if (!in_array($filter, ['all', 'combat', 'economy', 'espionage', 'diplomatic'], true)) $filter = 'all';
        $view = $request->request->getString('view');
        $view = in_array($view, ['archives', 'filtered'], true) ? $view : '';
        try {
            $operation = $request->request->getString('operation');
            $removal = $request->request->getString('remove');
            if ($operation === 'remove_all') {
                $criteria = new \App\Service\Search\SearchCriteria($request->request->all(), PlayerTime::timezone($member->player));
                if ($view !== 'archives' || $request->request->getString('type', 'all') !== 'all' || $criteria->url() !== []
                    || $request->request->getString('confirm') !== 'remove_all') {
                    throw new \DomainException('Confirmez cette action depuis l’onglet Tous de vos archives personnelles, sans filtre de recherche.');
                }
                $count = $archives->removeAllFromArchives($member);
                $this->addFlash('success', $count === 0
                    ? 'Aucun rapport à supprimer de vos archives personnelles.'
                    : 'Tous les rapports ont été supprimés de vos archives personnelles.');
            } elseif ($request->request->has('read')) {
                $notices->consultSelection($member, $request->request->all('selected'), $clock->now());
                $this->addFlash('success', 'Les rapports sélectionnés sont marqués comme lus.');
            } elseif ($removal !== '') {
                $keys = $removal === 'selection' ? $request->request->all('selected') : [$removal];
                // Les anciens formulaires de retrait sans vue provenaient des archives.
                if ($request->request->getString('view', 'archives') === 'archives') {
                    $archives->removeFromArchives($member, $keys);
                } else {
                    $archives->removeUnarchived($member, $keys);
                }
                $this->addFlash('success', 'Suppression effectuée dans vos rapports personnels.');
            } else {
                if (!in_array($operation, ['archive', 'restore'], true)) {
                    throw new \DomainException('Action sur les rapports invalide.');
                }
                $keys = $request->request->has('single') ? [$request->request->getString('single')] : $request->request->all('selected');
                $archives->change($member, $keys, $operation === 'archive');
                $this->addFlash('success', $operation === 'archive' ? 'Rapports archivés. Vous pouvez les restaurer depuis les archives.' : 'Rapports restaurés dans votre liste.');
            }
        } catch (\DomainException $error) { $this->addFlash('error', $error->getMessage()); }
        try {$criteria=new \App\Service\Search\SearchCriteria($request->request->all(),PlayerTime::timezone($member->player));$extra=$criteria->url();} catch(\DomainException) {$extra=[];}
        return $this->redirectToRoute('app_combat_reports', $extra+['type'=>$filter, 'view'=>$view, 'page'=>max(1, $request->request->getInt('page', 1))]);
    }

    #[Route('/rapports/combat/{id}', name: 'app_combat_report', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function show(int $id, ReportShare $shares, UniverseContext $context, CombatReportReader $reader, GameCatalog $catalog, CombatReportPresenter $presenter, \App\Service\Combat\OccupationReportState $occupations, CombatReportIdentities $identities): Response
    {
        $membership = $context->membership();
        $log = $reader->findVisible($membership, $id);
        if (!$log) {
            throw $this->createNotFoundException();
        }
        $presentation = $presenter->present($log->snapshot, $log->rounds, $membership->id);
        $ownLoot = [];
        foreach ($log->snapshot['loot']['fleets'] ?? [] as $fleetId => $resources) {
            foreach ($log->snapshot['participants'] ?? [] as $participant) {
                if ((int) ($participant['fleet_id'] ?? 0) === (int) $fleetId && (int) ($participant['player_universe_id'] ?? 0) === $membership->id) {
                    foreach ($resources as $slug => $amount) {
                        $ownLoot[$slug] = ($ownLoot[$slug] ?? 0) + (int) $amount;
                    }
                }
            }
        }
        $resources = $catalog->rules()['resources'];
        $losses = $presenter->pillagedResources($log, $membership->id);

        return $shares->respond($membership, 'combat/report.html.twig', [
            'report' => $log,
            'resources' => $resources,
            'loot_rows' => $presenter->resourceRows($ownLoot, $resources),
            'opponent_identities' => $identities->visible($log, $membership, $presentation['viewer_defends']),
            'pillaged_rows' => $losses === null ? null : $presenter->resourceRows($losses, $resources),
            'membership' => $membership,
            'capture_state' => $occupations->forReport($log, $membership),
        ] + $presentation);
    }
}
