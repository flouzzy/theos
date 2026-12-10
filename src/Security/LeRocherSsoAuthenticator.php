<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Authenticates users on academie.lerocher.fr using the shared RSA-signed LEROCHER_SSO cookie
 * issued by app.lerocher.fr / admin.lerocher.fr.
 */
class LeRocherSsoAuthenticator extends AbstractAuthenticator
{
    use TargetPathTrait;

    private const COOKIE_NAME = 'LEROCHER_SSO';
    private const PUBLIC_KEY_ENDPOINT = 'https://admin.lerocher.fr/api/auth/sso/public-key';
    private const ME_ENDPOINT = 'https://admin.lerocher.fr/api/auth/me';
    private const SSO_LOGIN_URL = 'https://app.lerocher.fr/login';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RouterInterface $router,
        private readonly KernelInterface $kernel,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return $request->attributes->get('_route') === 'sso_lerocher_check'
            && $request->cookies->has(self::COOKIE_NAME)
            && trim((string) $request->cookies->get(self::COOKIE_NAME)) !== '';
    }

    public function authenticate(Request $request): Passport
    {
        $jwt = trim((string) $request->cookies->get(self::COOKIE_NAME, ''));
        $payload = $this->verifyJwt($jwt);

        $email = $payload['username'] ?? $payload['email'] ?? null;
        if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new CustomUserMessageAuthenticationException('Jeton de connexion Le Rocher invalide.');
        }

        return new SelfValidatingPassport(
            new UserBadge($email, function (string $userEmail) use ($jwt): User {
                $repo = $this->entityManager->getRepository(User::class);
                $user = $repo->findOneBy(['email' => $userEmail]);

                if (!$user) {
                    $profile = $this->fetchRemoteProfile($jwt);
                    $firstName = trim((string) ($profile['firstName'] ?? ''));
                    $lastName = trim((string) ($profile['lastName'] ?? ''));
                    $fullName = trim($firstName . ' ' . $lastName);
                    if ($fullName === '') {
                        $fullName = strstr($userEmail, '@', true) ?: $userEmail;
                    }

                    $user = new User();
                    $user->setEmail($userEmail);
                    $user->setFirstname($firstName !== '' ? $firstName : $fullName);
                    $user->setLastname($lastName);
                    $user->setFullname($fullName);
                    $user->setIsVerified(true);
                    $user->setPassword(bin2hex(random_bytes(32)));

                    $this->entityManager->persist($user);
                    $this->entityManager->flush();
                }

                return $user;
            }),
            [new RememberMeBadge()]
        );
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $targetPath = $this->getTargetPath($request->getSession(), $firewallName);
        if ($targetPath) {
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->router->generate('home'));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        // If the SSO cookie expired, redirect seamlessly to the central Le Rocher login portal
        $checkUrl = $this->router->generate('sso_lerocher_check', [], UrlGeneratorInterface::ABSOLUTE_URL);
        if (str_starts_with($checkUrl, 'http://') && str_ends_with($request->getHost(), 'lerocher.fr')) {
            $checkUrl = 'https://' . substr($checkUrl, 7);
        }

        return new RedirectResponse(self::SSO_LOGIN_URL . '?return_to=' . rawurlencode($checkUrl));
    }

    /**
     * Verifies RS256 signature and expiration of the JWT using the cached RSA public key.
     *
     * @return array<string, mixed>
     */
    private function verifyJwt(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new CustomUserMessageAuthenticationException('Format de jeton SSO invalide.');
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $header = json_decode($this->base64UrlDecode($headerB64), true);
        $payload = json_decode($this->base64UrlDecode($payloadB64), true);
        $signature = $this->base64UrlDecode($sigB64);

        if (!is_array($header) || !is_array($payload) || ($header['alg'] ?? '') !== 'RS256') {
            throw new CustomUserMessageAuthenticationException('Algorithme de jeton SSO non supporté.');
        }

        if (isset($payload['exp']) && (int) $payload['exp'] < time()) {
            throw new CustomUserMessageAuthenticationException('Session Le Rocher expirée.');
        }

        $publicKeyPem = $this->getPublicKeyPem();
        if (!$publicKeyPem) {
            throw new CustomUserMessageAuthenticationException('Impossible de vérifier la session Le Rocher.');
        }

        $verified = openssl_verify(
            $headerB64 . '.' . $payloadB64,
            $signature,
            $publicKeyPem,
            OPENSSL_ALGO_SHA256
        );

        if ($verified !== 1) {
            throw new CustomUserMessageAuthenticationException('Signature de session Le Rocher invalide.');
        }

        return $payload;
    }

    private function getPublicKeyPem(): ?string
    {
        $cacheFile = $this->kernel->getCacheDir() . '/lerocher_sso_pubkey.pem';
        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 86400) {
            $cached = trim((string) @file_get_contents($cacheFile));
            if ($cached !== '') {
                return $cached;
            }
        }

        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 4,
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents(self::PUBLIC_KEY_ENDPOINT, false, $ctx);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        $pem = is_array($data) ? trim((string) ($data['publicKey'] ?? '')) : '';
        if ($pem !== '' && str_contains($pem, 'BEGIN PUBLIC KEY')) {
            @file_put_contents($cacheFile, $pem);
            return $pem;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchRemoteProfile(string $jwt): array
    {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 3,
                'header' => "Authorization: Bearer {$jwt}\r\nAccept: application/json\r\n",
                'ignore_errors' => true,
            ],
        ]);
        $raw = @file_get_contents(self::ME_ENDPOINT, false, $ctx);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private function base64UrlDecode(string $input): string
    {
        $remainder = strlen($input) % 4;
        if ($remainder !== 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }
        return (string) base64_decode(strtr($input, '-_', '+/'));
    }
}
