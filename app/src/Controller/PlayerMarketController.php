<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ResourceMarketRepository;
use App\Service\Market\{MarketPresentation, MarketPricing, PlayerMarket, StationPolicy};
use App\Service\Universe\UniverseContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class PlayerMarketController extends AbstractController
{
    #[Route('/bourse/joueurs', name: 'app_player_market', methods: ['GET', 'POST'])]
    public function page(Request $request, UniverseContext $context, ResourceMarketRepository $markets,
        PlayerMarket $players, MarketPresentation $presentation, \App\Repository\GameRepository $repo, \App\Service\Market\MarketStationSelection $selection): Response
    {
        $member = $context->membership();
        $planets = $repo->planets($member->universe,$member);
        $view = $selection->forPage($member, $planets, $request);
        $station = $view['station'];
        $returnColonies = array_values(array_filter($member->orderedColonies($planets), static fn ($planet): bool => $planet->solarSystem->galaxy->id === $view['stationGalaxy']->id));
        $market = $markets->find($member->universe, $station);
        $policy = StationPolicy::read($member->universe);
        $resource = $request->query->getString('resource', 'metal');
        if (!isset(MarketPricing::WEIGHTS[$resource])) {
            throw $this->createNotFoundException();
        }
        $saleResource = $request->query->getString('sale', $resource);
        if (!isset(MarketPricing::WEIGHTS[$saleResource])) {
            throw $this->createNotFoundException();
        }
        $session = $request->getSession();
        $draftKey = 'player_market_listing_'.$member->id.'_'.$saleResource.'_'.$station;
        if ($request->isMethod('POST')) {
            $fields = $request->request;
            $key = $fields->getString('key');
            if (!$this->isCsrfTokenValid('exchange_'.$member->id.'_'.$key, $fields->getString('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            try {
                $action = $fields->getString('action');
                if ($action === 'preview' && $market?->enabled) {
                    $terms = PlayerMarket::listingTerms($fields->getInt('quantity'), $fields->getString('price'),$policy['fee']);
                    $destination = $fields->getInt('destination', $returnColonies[0]->id ?? 0);
                    if (($returnColonies || $destination !== 0) && !in_array($destination, array_column($returnColonies, 'id'), true)) {
                        throw new \DomainException('Choisissez une de vos colonies dans cette galaxie.');
                    }
                    $terms += ['destination'=>$destination,'days'=>$policy['days']];
                    $session->set($draftKey, $terms + ['price' => $fields->getString('price'), 'key' => bin2hex(random_bytes(16))]);
                } elseif ($action === 'discard') {
                    $session->remove($draftKey);
                } elseif ($action === 'list') {
                    $draft = $session->get($draftKey);
                    if (!$draft || !hash_equals($draft['key'], $key)) {
                        throw new \DomainException('Vérifiez les conditions de mise en vente.');
                    }
                    $players->order($member, $key, 'list', $saleResource, $draft['quantity'], $draft['price'], 0, $draft, $station);
                    $session->remove($draftKey);
                    $this->addFlash('success', 'Offre publiée. La taxe de mise en vente a été prélevée.');
                } else {
                    $players->order($member, $key, $action, $resource, $fields->getInt('quantity'), '', $fields->getInt('offer'), station: $station);
                    $this->addFlash('success', $action === 'cancel' ? 'Invendus rendus à votre dépôt.' : 'Achat livré dans votre dépôt.');
                }
            } catch (\DomainException $error) {
                $this->addFlash('error', $error->getMessage());
            }
            return $this->redirectToRoute('app_player_market', $view['stationParams'] + ['resource' => $resource, 'sale' => $saleResource], Response::HTTP_SEE_OTHER);
        }

        $page = min(100000000, max(1, $request->query->getInt('page', 1)));
        $offers = $market?->enabled ? $markets->offers($member, $resource, $page, $station) : [];
        $visibleOffers = array_slice($offers, 0, 20);
        $offerKeys = [];
        foreach ($visibleOffers as $offer) {
            $offerKeys[$offer->id] = bin2hex(random_bytes(16));
        }

        return $this->render('market/players.html.twig', $view + [
            'goods' => $players->account($member)?->goodsAt($station) ?? [],
            'banner' => $presentation->banner($member->universe, 'exchange'),
            'member' => $member, 'market' => $market, 'account' => $players->account($member),
            'labels' => MarketPresentation::LABELS, 'resource' => $resource, 'saleResource' => $saleResource, 'page' => $page,
            'offers' => $visibleOffers, 'offerKeys' => $offerKeys, 'more' => count($offers) > 20,
            'draft' => $session->get($draftKey), 'rows' => $market?->enabled ? $presentation->rows($market) : [], 'key' => bin2hex(random_bytes(16)),
            'planets'=>$returnColonies,'policy'=>$policy,'fee' => $policy['fee'], 'maxLot' => MarketPricing::MAX_LOT,
        ]);
    }
}
