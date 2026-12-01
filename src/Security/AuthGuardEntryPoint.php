<?php

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

class AuthGuardEntryPoint implements AuthenticationEntryPointInterface
{
    public const TARGET_PATH_COOKIE = 'nineprospect_target_path';

    public function __construct(
        #[Autowire(param: 'modeAuth')]
        private string $modeAuth,
        private CasService $casService,
        private OidcClient $oidcClient,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return match ($this->modeAuth) {
            'CAS' => $this->startCas($request),
            'OIDC' => $this->startOidc($request),
            default => new RedirectResponse($this->urlGenerator->generate('app_login')),
        };
    }

    private function startOidc(Request $request): RedirectResponse
    {
        $response = new RedirectResponse($this->oidcClient->createAuthorizationUrlSymfonySession($request->getSession()));

        // Si le cookie de session (lifetime 1h) a déjà expiré, la requête
        // n'a pas de session précédente : Symfony n'enregistre pas l'URL
        // demandée en session (ExceptionListener::setTargetPath) et la
        // reconnexion silencieuse SSO ramènerait à app_home. On garde donc
        // l'URL dans un cookie de court durée, consommé par
        // OidcAuthenticator::onAuthenticationSuccess.
        if ($request->isMethod('GET') && !$request->isXmlHttpRequest()) {
            $response->headers->setCookie(Cookie::create(
                self::TARGET_PATH_COOKIE,
                $request->getUri(),
                time() + 600,
                '/',
                httpOnly: true,
                sameSite: Cookie::SAMESITE_STRICT,
            ));
        }

        return $response;
    }

    private function startCas(Request $request): Response
    {
        $this->casService->init($request);
        \phpCAS::forceAuthentication();

        return new Response('', Response::HTTP_FOUND);
    }
}
