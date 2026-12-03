<?php
declare(strict_types=1);

namespace App\Service\Report;

use App\Entity\{Player, PlayerUniverse};
use App\Service\Player\PlayerTime;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\{JsonResponse, RedirectResponse, RequestStack, Response};
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, NotFoundHttpException};
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\{CsrfToken, CsrfTokenManagerInterface};
use Twig\Environment;

final readonly class ReportShare
{
    public function __construct(
        private Environment $twig,
        private RequestStack $requests,
        private CsrfTokenManagerInterface $csrf,
        private UrlGeneratorInterface $urls,
        private Filesystem $files,
        #[Autowire('%kernel.project_dir%/var/rapports-partages/%kernel.environment%')] private string $directory,
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {}

    /** Le contrôleur a déjà vérifié le droit de ce membre de lire cette fiche. */
    public function respond(PlayerUniverse $member, string $template, array $view): Response
    {
        $request = $this->requests->getCurrentRequest();
        $headers = ['Cache-Control' => 'private, no-store'];
        if (!$request->isMethod('POST')) {
            return new Response($this->twig->render($template, $view), headers: $headers);
        }
        $scope = implode(':', ['partage', $member->id, $request->attributes->get('_route'), $request->attributes->getInt('id')]);
        if (!$this->csrf->isTokenValid(new CsrfToken($scope, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException();
        }

        // Un même lecteur conserve un lien stable et son propre point de vue sur le combat.
        $key = hash_hmac('sha256', 'v2:'.$scope, $this->secret);
        $path = $this->directory.'/'.$key.'.html';
        if (!is_file($path)) {
            $this->files->mkdir($this->directory, 0700);
            $content = $this->twig->load($template)->renderBlock('body', ['shared_report' => true, 'preferences' => ['timezone' => PlayerTime::timezone($member->player)]] + $view);
            // Publier un fichier complet en une opération. Deux clics concurrents conservent le premier instantané.
            $temporary = $this->files->tempnam($this->directory, 'creation-');
            try {
                $this->files->dumpFile($temporary, $content);
                if (!@link($temporary, $path) && !is_file($path)) {
                    throw new \RuntimeException('Création du partage impossible.');
                }
            } finally {
                $this->files->remove($temporary);
            }
        }
        $url = $this->urls->generate('app_report_shared', ['key' => $key], UrlGeneratorInterface::ABSOLUTE_URL);
        return $request->getPreferredFormat() === 'json'
            ? new JsonResponse(['url' => $url], headers: $headers)
            : new RedirectResponse($url, Response::HTTP_SEE_OTHER, $headers);
    }

    public function read(string $key, ?Player $viewer = null): Response
    {
        $path = $this->directory.'/'.$key.'.html';
        if (!preg_match('/^[a-f0-9]{64}$/D', $key) || !is_file($path)) {
            throw new NotFoundHttpException();
        }
        $zone = new \DateTimeZone(PlayerTime::timezone($viewer));
        // Le fichier reste figé. Seules les balises d’heure écrites par nos fiches sont adaptées à la lecture.
        $content = preg_replace_callback(
            '~(<time datetime="(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00)" data-report-instant>)[^<]*(</time>)~',
            static fn (array $match): string => $match[1].(new \DateTimeImmutable($match[2]))
                ->setTimezone($zone)->format('d/m/Y à H:i T').$match[3],
            $this->files->readFile($path),
        );

        return new Response($this->twig->render('combat/shared_report.html.twig', ['report_content' => $content]), headers: [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; style-src 'self'; script-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
        ]);
    }
}
