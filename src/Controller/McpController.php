<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\Mcp\McpAuthService;
use App\Service\Mcp\McpToolRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Remote MCP Server over Streamable HTTP (JSON-RPC 2.0) at https://academie.lerocher.fr/mcp.
 * Supports negotiated MCP protocol versions 2025-11-25, 2025-06-18, and 2025-03-26.
 */
final class McpController extends AbstractController
{
    /** @var list<string> */
    private const SUPPORTED_PROTOCOL_VERSIONS = [
        '2025-11-25',
        '2025-06-18',
        '2025-03-26',
    ];

    public function __construct(
        private readonly McpAuthService $authService,
        private readonly McpToolRegistry $toolRegistry,
    ) {
    }

    #[Route('/mcp', name: 'mcp_endpoint', methods: ['POST', 'GET', 'DELETE'])]
    public function handle(Request $request): Response
    {
        $startedAt = microtime(true);

        if ($request->isMethod('GET')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, [
                'Allow' => 'POST, DELETE',
                'Cache-Control' => 'no-store',
            ]);
        }

        $token = $this->authService->authenticateRequest($request);
        if ($token === null) {
            $this->authService->recordAudit(
                token: null,
                method: $request->getMethod(),
                toolName: null,
                arguments: null,
                status: 'unauthorized',
                errorMessage: 'Jeton Bearer manquant, invalide ou révoqué.',
                durationMs: $this->elapsedMs($startedAt),
                request: $request,
            );

            return $this->jsonRpcError(
                id: null,
                code: -32001,
                message: 'Unauthorized: valid Bearer token required.',
                httpStatus: Response::HTTP_UNAUTHORIZED,
                extraHeaders: ['WWW-Authenticate' => 'Bearer realm="academie-lerocher-mcp"'],
            );
        }

        if ($request->isMethod('DELETE')) {
            return new Response('', Response::HTTP_NO_CONTENT, [
                'Cache-Control' => 'no-store',
            ]);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload) || ($payload['jsonrpc'] ?? null) !== '2.0' || !is_string($payload['method'] ?? null)) {
            $this->authService->recordAudit($token, 'invalid_jsonrpc', null, null, 'error', 'Payload JSON-RPC 2.0 invalide.', $this->elapsedMs($startedAt), $request);

            return $this->jsonRpcError(null, -32600, 'Invalid JSON-RPC 2.0 request.', Response::HTTP_BAD_REQUEST);
        }

        $method = $payload['method'];
        $id = $payload['id'] ?? null;
        $isNotification = !array_key_exists('id', $payload);
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        $sessionId = trim((string) $request->headers->get('Mcp-Session-Id', '')) ?: bin2hex(random_bytes(16));

        if ($isNotification || str_starts_with($method, 'notifications/')) {
            return new Response('', Response::HTTP_ACCEPTED, [
                'Mcp-Session-Id' => $sessionId,
                'Cache-Control' => 'no-store',
            ]);
        }

        if ($method === 'initialize') {
            $requestedVersion = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
            $negotiatedVersion = in_array($requestedVersion, self::SUPPORTED_PROTOCOL_VERSIONS, true)
                ? $requestedVersion
                : self::SUPPORTED_PROTOCOL_VERSIONS[0];

            $this->authService->recordAudit($token, 'initialize', null, ['protocolVersion' => $requestedVersion], 'ok', null, $this->elapsedMs($startedAt), $request);

            $instructions = $token->hasGradesAccess()
                ? 'Serveur MCP academie.lerocher.fr (périmètre étendu notes). Pilotage pédagogique et opérationnel + gestion strictement limitée aux notes d\'évaluation (brouillon par défaut, confirmation explicite, verrou optimiste, audit dédié). Zéro email/message/paiement, zéro notification automatique, zéro suppression directe.'
                : 'Serveur MCP academie.lerocher.fr. Pilotage pédagogique et opérationnel (cours, modules, leçons, quiz, cohortes, calendrier, pages, couvertures) avec publication autorisée. Zéro donnée personnelle étudiant (PII), zéro suppression directe.';

            return $this->jsonRpcResult($id, [
                'protocolVersion' => $negotiatedVersion,
                'capabilities' => [
                    'tools' => ['listChanged' => false],
                ],
                'serverInfo' => [
                    'name' => 'academie-lerocher-mcp',
                    'version' => '1.1.0',
                ],
                'instructions' => $instructions,
            ], $sessionId);
        }

        if ($method === 'ping') {
            return $this->jsonRpcResult($id, new \stdClass(), $sessionId);
        }

        if ($method === 'tools/list') {
            $this->authService->recordAudit($token, 'tools/list', null, null, 'ok', null, $this->elapsedMs($startedAt), $request);

            return $this->jsonRpcResult($id, ['tools' => $this->toolRegistry->listTools($token)], $sessionId);
        }

        if ($method === 'tools/call') {
            $toolName = is_string($params['name'] ?? null) ? trim($params['name']) : '';
            $toolArgs = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

            if ($toolName === '') {
                return $this->jsonRpcError($id, -32602, 'Missing required parameter "name".', Response::HTTP_OK, ['Mcp-Session-Id' => $sessionId]);
            }

            try {
                $outcome = $this->toolRegistry->callTool($toolName, $toolArgs, $token);
                $isError = !$outcome['ok'];
                if ($isError) {
                    $structured = ['error' => $outcome['error'] ?? 'Erreur métier.'];
                    if (isset($outcome['error_data']) && is_array($outcome['error_data'])) {
                        $structured = array_merge($structured, $outcome['error_data']);
                    }
                } else {
                    $structured = $outcome['data'] ?? [];
                }

                $auditPayload = $toolArgs;
                if (isset($outcome['audit_diff']) && is_array($outcome['audit_diff'])) {
                    $auditPayload['_audit_diff'] = $outcome['audit_diff'];
                }

                $this->authService->recordAudit(
                    token: $token,
                    method: 'tools/call',
                    toolName: $toolName,
                    arguments: $auditPayload,
                    status: $isError ? 'error' : 'ok',
                    errorMessage: $isError ? ($outcome['error'] ?? 'Erreur métier.') : null,
                    durationMs: $this->elapsedMs($startedAt),
                    request: $request,
                );

                $textPayload = json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}';

                return $this->jsonRpcResult($id, [
                    'content' => [['type' => 'text', 'text' => $textPayload]],
                    'structuredContent' => $structured,
                    'isError' => $isError,
                ], $sessionId);
            } catch (\Throwable $e) {
                $this->authService->recordAudit($token, 'tools/call', $toolName, $toolArgs, 'error', $e->getMessage(), $this->elapsedMs($startedAt), $request);

                return $this->jsonRpcResult($id, [
                    'content' => [['type' => 'text', 'text' => 'Erreur interne lors de l\'exécution de l\'outil.']],
                    'isError' => true,
                ], $sessionId);
            }
        }

        $this->authService->recordAudit($token, $method, null, null, 'error', 'Méthode JSON-RPC non supportée.', $this->elapsedMs($startedAt), $request);

        return $this->jsonRpcError($id, -32601, sprintf('Method not found: %s', $method), Response::HTTP_OK, ['Mcp-Session-Id' => $sessionId]);
    }

    /** @param array<string, mixed>|\stdClass $result */
    private function jsonRpcResult(mixed $id, array|\stdClass $result, string $sessionId): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ], Response::HTTP_OK, [
            'Mcp-Session-Id' => $sessionId,
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param array<string, string> $extraHeaders */
    private function jsonRpcError(mixed $id, int $code, string $message, int $httpStatus, array $extraHeaders = []): JsonResponse
    {
        return new JsonResponse([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ], $httpStatus, array_merge(['Cache-Control' => 'no-store'], $extraHeaders));
    }

    private function elapsedMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }
}
