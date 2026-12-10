<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{GuildHall, GuildMember, Planet, PlayerUniverse};
use App\Repository\{GameRepository, GuildCommandRepository, GuildHallConvoyRepository, GuildHallRepository};
use App\Service\Guild\{GuildCommandBerth, GuildCommandPlanning, GuildCommandSortieDeparture, GuildHallFunding};
use App\Service\Player\{DiplomacyAccessPolicy, RelationResolver, VacationCalendar};
use App\Service\Universe\UniverseContext;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Routing\Attribute\Route;

final class GuildCommandController extends AbstractController
{
    private const REVIEW = 'guild_command_sortie_review';

    public function __construct(
        private readonly UniverseContext $context,
        private readonly RelationResolver $relations,
        private readonly GuildHallFunding $funding,
        private readonly GuildHallRepository $halls,
        private readonly GameRepository $game,
        private readonly GuildCommandRepository $commands,
        private readonly DiplomacyAccessPolicy $policy,
        private readonly VacationCalendar $vacations,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/guildes/hall/centre', name: 'app_guild_hall_command', methods: ['GET'])]
    public function show(Request $request, GuildHallConvoyRepository $convoys): Response
    {
        [$actor, $hall, $mayLead, $mayAct] = $this->access();
        $pages = $this->commands->openPlanPages($hall);
        $page = min($pages, max(1, $request->query->getInt('page', 1)));
        $plans = $this->commands->openPlans($hall, $page);
        $requestedId = $request->query->getInt('plan', $plans[0]->id ?? 0);
        $byId = array_column($plans, null, 'id');
        if ($request->query->has('plan') && !isset($byId[$requestedId])) {
            $byId[$requestedId] = $this->commands->openPlan($hall, $requestedId)
                ?? throw $this->createNotFoundException('Plan inaccessible.');
        }
        $targets = $this->commands->planTargets(array_values($byId), $actor);
        $rows = [];
        foreach ($byId as $plan) {
            $target = $targets[$plan->targetColonyId] ?? null;
            $rows[$plan->id] = ['plan' => $plan, 'target' => $target?->owner?->id === $plan->targetOwnerId ? $target : null];
        }
        $selected = $rows[$requestedId] ?? null;
        $rows = array_intersect_key($rows, array_column($plans, null, 'id'));

        $search = mb_substr(trim($request->query->getString('q')), 0, 80);
        $consents = $selected === null ? [] : $this->commands->consents($selected['plan'], $mayLead ? null : $actor);
        $berths = $selected === null ? [] : array_values(array_filter(
            $convoys->commandBerths($hall->guild, $actor),
            static fn ($receipt): bool => $receipt->hallId === $hall->id
                && $receipt->fleet->destinationSystem?->id === $hall->solarSystem?->id,
        ));
        $review = $request->getSession()->get(self::REVIEW);
        if (!$mayLead || !$mayAct || !is_array($review) || $review['actor'] !== $actor->id
            || $selected === null || $review['hall'] !== $hall->id || $review['plan'] !== $selected['plan']->id
            || $review['expires'] < $this->clock->now()->getTimestamp()
            || !hash_equals($review['key'], $request->query->getString('review'))) {
            $review = null;
        }

        return $this->render('player/guild_command.html.twig', [
            'guild' => $hall->guild, 'hall' => $hall, 'actor' => $actor,
            'may_lead' => $mayLead, 'may_act' => $mayAct, 'plans' => $rows, 'page' => $page, 'pages' => $pages, 'selected' => $selected,
            'targets' => $mayLead && $mayAct ? $this->commands->knownTargets($actor, $hall, $search) : [],
            'search' => $search, 'consents' => $consents, 'berths' => $berths, 'review' => $review,
            'action_keys' => [
                'open' => bin2hex(random_bytes(16)),
                'review' => bin2hex(random_bytes(16)),
                'berths' => array_column(array_map(static fn ($receipt): array => [
                    'id' => $receipt->fleet->id, 'key' => bin2hex(random_bytes(16)),
                ], $berths), 'key', 'id'),
            ],
        ]);
    }

    #[Route('/guildes/hall/centre', name: 'app_guild_hall_command_apply', methods: ['POST'])]
    public function apply(Request $request, GuildCommandPlanning $planning, GuildCommandSortieDeparture $departure): Response
    {
        [$actor, $hall, $mayLead, $mayAct] = $this->access();
        $input = $request->request;
        $action = $input->getString('operation');
        $plan = $input->getInt('plan');
        $params = $plan > 0 ? ['plan' => $plan] : [];
        if (!$mayAct || !$this->isCsrfTokenValid('guild_command_'.$hall->id, $input->getString('_token'))) {
            throw $this->createAccessDeniedException('Formulaire expiré. Rouvrez le Centre de commandement.');
        }

        try {
            $session = $request->getSession();
            $key = $input->getString('request_key');
            if (!preg_match('/^[0-9a-f]{32}$/D', $key)) {
                throw new \DomainException('Formulaire expiré. Rouvrez le Centre de commandement.');
            }
            if (in_array($action, ['open', 'review', 'launch'], true) && !$mayLead) {
                throw new \DomainException('Votre grade ne permet pas de préparer ou de lancer une sortie.');
            }
            switch ($action) {
                case 'open':
                    $opened = $planning->open($actor, $hall->guild->id, $hall->id, $input->getInt('target'), $key);
                    $params = $opened !== null ? ['plan' => $opened->id] : [];
                    break;
                case 'consent':
                    if ($planning->consent($actor, $hall->guild->id, $hall->id, $plan, $input->getInt('fleet'), $key)) {
                        $this->addFlash('success', 'Accord enregistré. Votre flotte reste à quai jusqu’au lancement.');
                    }
                    break;
                case 'withdraw':
                    if ($planning->withdraw($actor, $hall->guild->id, $hall->id, $plan, $input->getInt('fleet'), $key)) {
                        $this->addFlash('success', 'Accord retiré. La flotte ne peut plus partir avec ce plan.');
                    }
                    break;
                case 'review':
                    $selection = $this->selection($input->all('fleets'));
                    $speed = $input->getInt('speed');
                    if (!in_array($speed, [25, 50, 75, 100], true)) {
                        throw new \DomainException('Choisissez une allure proposée.');
                    }
                    $quote = $planning->preview($actor, $hall->guild->id, $hall->id, $plan, $selection, $speed / 100);
                    $reviewKey = bin2hex(random_bytes(16));
                    $session->set(self::REVIEW, [
                        'key' => $reviewKey, 'actor' => $actor->id, 'hall' => $hall->id,
                        'plan' => $plan, 'fleets' => $selection, 'speed' => $speed, 'quote' => $quote,
                        'expires' => $this->clock->now()->getTimestamp() + 300,
                    ]);
                    $params['review'] = $reviewKey;
                    break;
                case 'launch':
                    $review = $session->get(self::REVIEW);
                    if (!is_array($review) || $review['actor'] !== $actor->id || $review['hall'] !== $hall->id
                        || $review['plan'] !== $plan || $review['expires'] < $this->clock->now()->getTimestamp()
                        || !hash_equals($review['key'], $key)) {
                        throw new \DomainException('Le devis a expiré. Recalculez-le avant de lancer la sortie.');
                    }
                    $launched = $departure->launch(
                        $actor, $hall->guild->id, $hall->id, $plan, $review['fleets'],
                        $review['speed'] / 100, $key, $review['quote']['confirmation'],
                    );
                    $session->remove(self::REVIEW);
                    if ($launched !== null) {
                        $this->addFlash('success', 'Sortie lancée. Les flottes sont programmées pour arriver ensemble.');
                    }
                    $params = [];
                    break;
                default:
                    throw new \DomainException('Action du Centre inconnue.');
            }
        } catch (\DomainException $error) {
            $this->addFlash('error', $error->getMessage());
        }

        return $this->redirectToRoute('app_guild_hall_command', $params, Response::HTTP_SEE_OTHER);
    }

    /** @return array{PlayerUniverse, GuildHall, bool, bool} */
    private function access(): array
    {
        $actor = $this->context->membership();
        $guild = $this->relations->guild($actor);
        $hall = $guild !== null ? $this->halls->forGuild($guild) : null;
        if ($guild === null || $hall?->placedAt === null || $this->funding->target($actor->universe) === null || !$this->funding->availableIn($actor->universe)
            || !GuildCommandBerth::built($this->game, $hall)) {
            throw $this->createNotFoundException('Centre de commandement indisponible.');
        }
        $membership = $this->game->one(GuildMember::class, ['guild' => $guild, 'playerUniverse' => $actor]);

        return [$actor, $hall, $this->policy->allows($membership, DiplomacyAccessPolicy::COMMAND_SORTIE), !$this->vacations->isActive($actor)];
    }

    /** @return list<int> */
    private function selection(array $values): array
    {
        $ids = [];
        foreach (array_values($values) as $value) {
            $id = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
            if ($id === false || $id < 1 || isset($ids[$id])) {
                throw new \DomainException('Sélection de flottes invalide.');
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }
}
