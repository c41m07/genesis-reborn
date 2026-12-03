<?php
namespace App\Controller;

use App\Service\Media\WebpEncoder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use App\Service\Boost\InventoryGiftNotices;
use App\Service\Notification\JournalService;
use App\Entity\{Guild,GuildMember,PlayerUniverse};
use App\Repository\GameRepository;
use App\Service\Player\{GuildRecruitmentView,PreferencesService,RelationResolver,SocialMessageService};
use App\Service\Admin\AdminService;
use App\Service\Universe\UniverseContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Uid\Uuid;

final class SocialMessageController extends AbstractController
{
    #[Route('/messages/non-lus', name: 'app_messages_unread', methods: ['GET'])]
    public function unread(Request $request, UniverseContext $context, SocialMessageService $messages, GameRepository $repo, JournalService $journal, PreferencesService $preferences, GuildRecruitmentView $recruitment, InventoryGiftNotices $gifts, \App\Service\Player\Achievements $achievements, \Psr\Clock\ClockInterface $clock): Response
    {
        $membership = $context->membership();
        $conversations = $request->query->getString('conversations', '1');
        if (!in_array($conversations, ['0', '1'], true)) {
            throw new BadRequestHttpException('Mode de lecture des conversations invalide.');
        }
        $unreadGuild = $messages->unreadGuildCount($membership);
        $guildMember = $repo->one(GuildMember::class, ['playerUniverse' => $membership]);
        // Cette actualisation existe déjà dans le menu. Le signal Mercure réveille la lecture,
        // mais ne prouve pas qu’un événement relayé tardivement reste non consulté.
        $giftSummary = $gifts->summary($membership);
        $summary = [
            'unread' => $messages->unreadPrivateCount($membership) + $unreadGuild,
            'achievementUnread' => $achievements->unread($membership->player),
            'guildRecruitmentCount' => $recruitment->unread($membership, $guildMember),
            'inventoryGiftCount' => $giftSummary['count'],
            'inventoryTabs' => array_intersect_key($giftSummary, array_flip(['boosts', 'boxes', 'pending'])),
            'orbitDecisions' => $repo->orbitDecisionsDue($membership, $clock->now()),
            'journalUnread' => $journal->unreadCount($membership) > 0,
            'membership' => $membership->id,
        ];
        if ($conversations === '1') {
            $guild = $guildMember?->guild;
            $summary['conversations'] = $this->renderView('player/_message_contacts.html.twig', [
                'contacts' => $repo->messageContacts($membership),
                'preferences' => $preferences->for($membership->player),
                'guild' => $guild?->archivedAt === null ? $guild : null,
                'unreadGuild' => $unreadGuild,
                'peer' => $repo->find(PlayerUniverse::class, $request->query->getInt('with')),
                'activeChannel' => in_array($request->query->getString('channel'), ['global', 'guild'], true) ? $request->query->getString('channel') : 'private',
            ]);
        }
        return $this->json($summary, headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/messages', name: 'app_messages', methods: ['GET', 'POST'])]
    public function index(Request $request, UniverseContext $context, SocialMessageService $messages, RelationResolver $relations, GameRepository $repo, AdminService $admin): Response
    {
        $membership = $context->membership();
        if ($request->isMethod('POST')) {
            $action = (string) $request->request->get('action');
            $tokenId = match ($action) { 'global' => 'global_message', 'guild' => 'guild_message', 'report' => 'private_message_report', default => 'private_message' };
            if (in_array($action, ['private', 'guild', 'global'], true)) $tokenId .= '_'.$membership->id;
            if (!$this->isCsrfTokenValid($tokenId, $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Formulaire expiré.');
            }
            try {
                if ($action === 'report') {
                    $admin->reportMessage($membership, (int) $request->request->get('message_id'), (string) $request->request->get('reason'));
                    $this->addFlash('success', 'Signalement transmis à la modération.');
                    return $this->redirectToRoute('app_messages', ['with' => (int) $request->request->get('with')]);
                }
                $file = $request->files->get('image');
                if ($file !== null && !$file instanceof UploadedFile) {
                    throw new \DomainException('Choisissez une seule image.');
                }
                $image = $file === null ? null : WebpEncoder::encode($file, 2 * 1024 * 1024, 9_000_000);
                if ($action === 'private') {
                    $peerId = (int) $request->request->get('recipient');
                    $messages->sendPrivate($membership, $peerId, (string) $request->request->get('content'), $request->request->getString('submission_id'), $image);
                    $this->addFlash('success', 'Message privé envoyé.');
                    return $this->redirectToRoute('app_messages', ['with' => $peerId]);
                }
                if ($action === 'global') {
                    $messages->sendGlobal($membership, (string) $request->request->get('content'), $request->request->getString('submission_id'), $image);
                    return $this->redirectToRoute('app_messages', ['channel' => 'global']);
                }
                if ($action === 'guild') {
                    $expectedGuildId = $request->request->has('guild_id') || $image !== null ? $request->request->getInt('guild_id') : null;
                    $messages->sendGuild($membership, (string) $request->request->get('content'), $request->request->getString('submission_id'), $image, $expectedGuildId);
                    $this->addFlash('success', 'Message envoyé à la guilde.');
                    return $this->redirectToRoute('app_messages', ['channel' => 'guild']);
                } else {
                    throw new \DomainException('Action de message inconnue.');
                }
            } catch (\DomainException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }

            return $this->redirectToRoute('app_messages', match ($action) {
                'global', 'guild' => ['channel' => $action],
                'private' => ['with' => $request->request->getInt('recipient')],
                default => [],
            });
        }

        $activeChannel = in_array($request->query->getString('channel'), ['global', 'guild'], true) ? $request->query->getString('channel') : 'private';
        $peerId = $activeChannel === 'private' ? $request->query->getInt('with') : 0;
        $peer = null;
        $conversation = [];
        if ($peerId > 0) {
            try {
                $peer = $repo->find(PlayerUniverse::class, $peerId);
                $conversation = $messages->privateConversation($membership, $peerId);
            } catch (\DomainException) {
                $peer = null;
            }
        }

        $guild = $relations->guild($membership);
        $guildConversation = $guild && $activeChannel === 'guild' ? $messages->guildConversation($membership, $guild) : [];
        $search = mb_substr(trim($request->query->getString('q')), 0, 40);

        return $this->render('player/messages.html.twig', [
            'membership' => $membership,
            'contacts' => $repo->messageContacts($membership),
            'search' => $search,
            'searchResults' => $repo->searchMessageRecipients($membership, $search),
            'unreadGuild' => $messages->unreadGuildCount($membership),
            'peer' => $peer,
            'conversation' => $conversation,
            'guild' => $guild,
            'guildConversation' => $guildConversation,
            'globalConversation' => $activeChannel === 'global' ? $messages->globalConversation($membership) : [],
            'unreadPrivate' => $messages->unreadPrivateCount($membership),
            'activeChannel' => $activeChannel,
            'submissionId' => Uuid::v4()->toRfc4122(),
        ]);
    }
}
