<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{NorthpolWave, Planet, PlayerUniverse};
use App\Repository\{GameRepository, NorthpolBoardRepository};
use App\Service\Catalog\GameCatalog;
use App\Service\Northpol\NorthpolDeparture;
use App\Service\Universe\UniverseContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class NorthpolFleetController extends AbstractController
{
    private const QUOTES = 'northpol_fleet_quotes';
    private const DRAFT = 'northpol_fleet_draft';

    public function __construct(
        private readonly UniverseContext $context,
        private readonly NorthpolBoardRepository $boards,
        private readonly GameRepository $game,
        private readonly GameCatalog $catalog,
        private readonly NorthpolDeparture $departure,
    ) {}

    #[Route('/evenements/northpol/{id}/flotte', name: 'app_northpol_fleet', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'POST'])]
    public function prepare(int $id, Request $request): Response
    {
        $member = $this->context->membership();
        $session = $request->getSession();
        $scope = $member->id.':'.$id;
        $retained = $request->isMethod('GET') ? $session->get(self::DRAFT) : null;
        $retained = is_array($retained) && $retained['scope'] === $scope ? $retained : [];
        if ($retained !== [] && $request->query->has('origin')) {
            // Le brouillon à usage unique contient les vaisseaux et l’allure de l’ancienne colonie.
            $session->remove(self::DRAFT);
            $retained = [];
        }
        $posted = $request->isMethod('POST') ? $request->request : $request->query;
        $requestedWave = $posted->has('wave') ? $posted->getInt('wave') : ($retained['wave'] ?? null);
        $board = $this->boards->board($member, $id, $requestedWave);
        if ($board === null) {
            throw $this->createNotFoundException();
        }
        $csrf = 'northpol-fleet-'.$scope;
        if ($request->isMethod('POST') && !$this->isCsrfTokenValid($csrf, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré.');
        }

        $quotes = $session->get(self::QUOTES, []);
        if ($request->isMethod('POST') && $request->request->getBoolean('edit')) {
            $quote = $quotes[$request->request->getString('quote')] ?? null;
            if (is_array($quote) && $quote['scope'] === $scope) {
                $session->set(self::DRAFT, $quote);
            } else {
                $this->addFlash('error', 'Le devis n’est plus disponible. Vérifiez la flotte avant de confirmer.');
            }

            return $this->redirectToRoute('app_northpol_fleet', ['id' => $id], Response::HTTP_SEE_OTHER);
        }
        if ($request->isMethod('POST') && $request->request->getBoolean('confirm')) {
            return $this->confirm($request, $member, $id, $scope, $quotes);
        }
        $config = $this->catalog->forUniverse($member->universe);
        $catalog = $config['catalog']['ships'];
        $fleetLimit = (int) $config['limits']['max_fleet_size'];
        $waves = array_column(array_filter($board['waves'], static fn (array $wave): bool => $wave['selectable']), null, 'id');
        $colonies = $member->orderedColonies($this->game->planets($member->universe, $member));
        $byId = [];
        foreach ($colonies as $colony) {
            $byId[$colony->id] = $colony;
        }
        if ($retained !== []) {
            $session->remove(self::DRAFT);
        }
        $waveId = $requestedWave ?? $board['next']['id'] ?? 0;
        $originId = $posted->getInt('origin', (int) ($retained['origin'] ?? $session->get('selected_planet_'.$member->id, 0)));
        if (!$request->isMethod('POST') && !$posted->has('origin') && !isset($byId[$originId])) {
            $originId = array_key_first($byId) ?? 0;
        }
        if (($request->isMethod('POST') || $posted->has('origin')) && !isset($byId[$originId])) {
            throw $this->createNotFoundException();
        }
        $origin = $byId[$originId] ?? null;
        $available = $origin instanceof Planet ? $this->departure->available($member, $origin) : [];
        $composition = $retained['composition'] ?? [];
        $orbitHours = (int) ($retained['orbitHours'] ?? 0);
        $speed = (int) ($retained['speed'] ?? 100);
        $error = $suggested = $review = $quoteKey = null;

        if ($request->isMethod('POST') && $origin instanceof Planet) {
            try {
                $composition = $this->composition($posted->all('ships'), $catalog, $fleetLimit);
                $duration = $posted->getString('orbitHours', '0');
                if (!preg_match('/^(?:0|[1-9][0-9]{0,2})$/D', $duration)) {
                    throw new \DomainException('Saisissez un nombre entier d’heures d’orbite.');
                }
                $orbitHours = (int) $duration;
                $speed = $posted->getInt('speed');
                if ($speed < 10 || $speed > 100 || $speed % 10 !== 0) {
                    throw new \DomainException('Choisissez une vitesse de 10 à 100 %.');
                }
                $wave = isset($waves[$waveId]) ? $this->game->find(NorthpolWave::class, $waveId) : null;
                if (!$wave instanceof NorthpolWave || $wave->edition->id !== $id) {
                    throw new \DomainException('Ce créneau est terminé ou indisponible. Choisissez une vague à venir.');
                }
                $review = $this->departure->preview($member, $origin, $wave, $composition, $speed / 100, $orbitHours);
                if ($review['orbitEnd'] !== null) {
                    $review['coveredWaves'] = array_column(array_filter($waves, static fn (array $candidate): bool =>
                        $candidate['startsAt'] >= $review['arrival'] && $candidate['startsAt'] < $review['orbitEnd']
                    ), 'waveNumber');
                }
                if ($review['arrival'] > $waves[$waveId]['startsAt']) {
                    $error = 'À cette vitesse, la flotte arriverait après le début de la vague.';
                    foreach ($waves as $candidate) {
                        if ($candidate['startsAt'] >= $review['arrival']) {
                            $suggested = $candidate;
                            break;
                        }
                    }
                } elseif ($review['fuelMissing'] > 0.000001) {
                    $error = 'Cette colonie n’a pas assez d’hydrogène pour réserver le carburant aller-retour.';
                } else {
                    $quoteKey = bin2hex(random_bytes(16));
                    // La confirmation ne reçoit aucun coût, vaisseau ni identifiant de vague modifiable.
                    $quotes[$quoteKey] = [
                        'scope' => $scope, 'origin' => $originId, 'wave' => $waveId, 'composition' => $composition,
                        'speed' => $speed, 'orbitHours' => $orbitHours, 'seconds' => $review['movement']['seconds'],
                        'fuel' => $review['movement']['total_fuel'], 'waveToken' => $wave->workToken,
                    ];
                    $session->set(self::QUOTES, array_slice($quotes, -6, null, true));
                }
            } catch (\DomainException $failure) {
                $error = $failure->getMessage();
            }
        }

        $response = $this->render('northpol/fleet.html.twig', compact(
            'board', 'waves', 'colonies', 'origin', 'available', 'catalog', 'fleetLimit', 'waveId',
            'speed', 'orbitHours', 'composition', 'error', 'review', 'suggested', 'quoteKey', 'csrf',
        ));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    private function confirm(Request $request, PlayerUniverse $member, int $id, string $scope, array $quotes): Response
    {
        $key = $request->request->getString('quote');
        $quote = $quotes[$key] ?? null;
        if (!is_array($quote) || $quote['scope'] !== $scope) {
            $this->addFlash('error', 'Le devis n’est plus disponible. Vérifiez la flotte avant de confirmer.');

            return $this->redirectToRoute('app_northpol_fleet', ['id' => $id], Response::HTTP_SEE_OTHER);
        }
        $origin = $this->game->find(Planet::class, $quote['origin']);
        $wave = $this->game->find(NorthpolWave::class, $quote['wave']);
        if (!$origin instanceof Planet || !$wave instanceof NorthpolWave || $wave->edition->id !== $id) {
            throw $this->createNotFoundException();
        }

        try {
            $flight = $this->departure->send($member, $origin, $wave, $quote['composition'], $quote['speed'] / 100, $key, [
                'seconds' => $quote['seconds'], 'fuel' => $quote['fuel'], 'waveToken' => $quote['waveToken'] ?? null,
            ], $quote['orbitHours'] ?? 0);
        } catch (\DomainException $failure) {
            $request->getSession()->set(self::DRAFT, $quote);
            $this->addFlash('error', $failure->getMessage());

            return $this->redirectToRoute('app_northpol_fleet', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $this->addFlash('success', $flight === null
            ? 'Ce départ était déjà enregistré. Aucun autre vaisseau n’a été envoyé.'
            : (($quote['orbitHours'] ?? 0) > 0
                ? 'Flotte envoyée vers Northpol. Carburant du trajet et de l’orbite réservé.'
                : 'Flotte envoyée pour défendre Northpol. Carburant aller-retour réservé.'));

        return $this->redirectToRoute('app_northpol', ['id' => $id], Response::HTTP_SEE_OTHER);
    }

    /** @return array<string,array<string,int>> */
    private function composition(array $input, array $catalog, int $remaining): array
    {
        $composition = [];
        foreach ($input as $slug => $ranks) {
            if (!isset($catalog[$slug]) || !is_array($ranks)) {
                throw new \DomainException('Composition de défense invalide.');
            }
            foreach ($ranks as $rank => $amount) {
                if (!in_array($rank, GameCatalog::TIERS, true) || !is_string($amount) || !preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $amount) || (int) $amount > $remaining) {
                    throw new \DomainException('La quantité ou le rang d’un vaisseau dépasse les limites de la flotte.');
                }
                $count = (int) $amount;
                if ($count > 0) {
                    $composition[$slug][$rank] = $count;
                    $remaining -= $count;
                }
            }
        }

        return $composition;
    }
}
