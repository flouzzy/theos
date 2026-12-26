<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpApiToken;
use App\Entity\McpAuditLog;
use App\Repository\McpApiTokenRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

final class McpAuthService
{
    public const TOKEN_PREFIX = 'ac_mcp_';

    public function __construct(
        private readonly McpApiTokenRepository $tokenRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Generates a new cryptographically secure Bearer token.
     * The plaintext value is returned ONCE and only its SHA-256 hash is persisted.
     *
     * @return array{token: McpApiToken, plain_token: string}
     */
    public function createToken(string $name, string $role = McpApiToken::ROLE_MCP_OPERATOR): array
    {
        $plain = self::TOKEN_PREFIX . bin2hex(random_bytes(32));
        $prefix = substr($plain, 0, 15) . '...';
        $hash = hash('sha256', $plain);

        $entity = new McpApiToken($name, $prefix, $hash, $role);
        $this->entityManager->persist($entity);
        $this->entityManager->flush();

        return [
            'token' => $entity,
            'plain_token' => $plain,
        ];
    }

    /**
     * @return array{token: McpApiToken, plain_token: string}
     */
    public function rotateToken(McpApiToken $existing): array
    {
        $existing->revoke();
        $this->entityManager->flush();

        return $this->createToken($existing->getName(), $existing->getRole());
    }

    public function revokeToken(McpApiToken $token): void
    {
        if ($token->isActive()) {
            $token->revoke();
            $this->entityManager->flush();
        }
    }

    public function authenticateRequest(Request $request): ?McpApiToken
    {
        $authHeader = trim((string) $request->headers->get('Authorization', ''));
        if ($authHeader === '' || !preg_match('/^Bearer\s+(.+)$/i', $authHeader, $matches)) {
            return null;
        }

        $plain = trim($matches[1]);
        if ($plain === '' || strlen($plain) < 20) {
            return null;
        }

        $hash = hash('sha256', $plain);
        $token = $this->tokenRepository->findActiveByHash($hash);
        if (!$token instanceof McpApiToken || !hash_equals($token->getTokenHash(), $hash)) {
            return null;
        }

        $token->markUsed();
        $this->entityManager->flush();

        return $token;
    }

    /**
     * @param array<string, mixed>|null $arguments
     */
    public function recordAudit(
        ?McpApiToken $token,
        string $method,
        ?string $toolName,
        ?array $arguments,
        string $status,
        ?string $errorMessage,
        int $durationMs,
        Request $request,
    ): void {
        $argsJson = null;
        if ($arguments !== null && $arguments !== []) {
            $sanitized = $arguments;
            if (isset($sanitized['image_base64']) && is_string($sanitized['image_base64'])) {
                $sanitized['image_base64'] = sprintf('[base64 omitted, %d chars]', strlen($sanitized['image_base64']));
            }
            $encoded = json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $argsJson = is_string($encoded) ? $encoded : null;
        }

        $rawIp = $request->headers->get('CF-Connecting-IP') ?: $request->getClientIp();
        $ipHash = $rawIp !== null && $rawIp !== '' ? substr(hash('sha256', $rawIp), 0, 16) : null;

        $log = new McpAuditLog(
            token: $token,
            tokenName: $token?->getName() ?? 'Non authentifié',
            method: $method,
            toolName: $toolName,
            argumentsJson: $argsJson,
            status: $status,
            errorMessage: $errorMessage,
            durationMs: $durationMs,
            clientIpHash: $ipHash,
        );

        $this->entityManager->persist($log);
        $this->entityManager->flush();
    }
}
