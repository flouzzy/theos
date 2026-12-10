<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class LeRocherSsoController extends AbstractController
{
    private const SSO_LOGIN_URL = 'https://app.lerocher.fr/login';

    #[Route('/sso/lerocher', name: 'sso_lerocher_start', methods: ['GET'])]
    public function start(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('home');
        }

        $checkUrl = $this->generateUrl('sso_lerocher_check', [], UrlGeneratorInterface::ABSOLUTE_URL);
        if (str_starts_with($checkUrl, 'http://') && str_ends_with($request->getHost(), 'lerocher.fr')) {
            $checkUrl = 'https://' . substr($checkUrl, 7);
        }

        // If the shared LEROCHER_SSO cookie is already present, authenticate immediately in 1 click
        if ($request->cookies->has('LEROCHER_SSO') && trim((string) $request->cookies->get('LEROCHER_SSO')) !== '') {
            return $this->redirectToRoute('sso_lerocher_check');
        }

        return new RedirectResponse(self::SSO_LOGIN_URL . '?return_to=' . rawurlencode($checkUrl));
    }

    #[Route('/sso/lerocher/check', name: 'sso_lerocher_check', methods: ['GET'])]
    public function check(Request $request): Response
    {
        // Normally intercepted by LeRocherSsoAuthenticator
        if ($this->getUser()) {
            return $this->redirectToRoute('home');
        }

        $checkUrl = $this->generateUrl('sso_lerocher_check', [], UrlGeneratorInterface::ABSOLUTE_URL);
        if (str_starts_with($checkUrl, 'http://') && str_ends_with($request->getHost(), 'lerocher.fr')) {
            $checkUrl = 'https://' . substr($checkUrl, 7);
        }

        return new RedirectResponse(self::SSO_LOGIN_URL . '?return_to=' . rawurlencode($checkUrl));
    }
}
