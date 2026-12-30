<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\McpApiToken;
use App\Repository\McpApiTokenRepository;
use App\Repository\McpAuditLogRepository;
use App\Repository\McpGradeAuditLogRepository;
use App\Service\Mcp\McpAuthService;
use App\Service\Mcp\McpToolRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/mcp-connector')]
final class McpAdminController extends AbstractController
{
    public function __construct(
        private readonly McpAuthService $authService,
        private readonly McpApiTokenRepository $tokenRepository,
        private readonly McpAuditLogRepository $auditLogRepository,
        private readonly McpGradeAuditLogRepository $gradeAuditLogRepository,
        private readonly McpToolRegistry $toolRegistry,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'admin_mcp_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $session = $request->getSession();
        $isPrefetch = $request->headers->get('Sec-Purpose') === 'prefetch'
            || $request->headers->get('Purpose') === 'prefetch'
            || $request->headers->get('X-Sec-Purpose') === 'prefetch';

        $newPlainToken = $session->get('ac_mcp_new_plain_token');
        $newTokenName = $session->get('ac_mcp_new_token_name');
        if ($newPlainToken !== null && !$isPrefetch) {
            $session->remove('ac_mcp_new_plain_token');
            $session->remove('ac_mcp_new_token_name');
        }

        $response = $this->render('admin/mcp/index.html.twig', [
            'tokens' => $this->tokenRepository->findAllOrdered(),
            'audit_logs' => $this->auditLogRepository->findLatest(50),
            'grade_audit_logs' => $this->gradeAuditLogRepository->findLatest(50),
            'tools' => $this->toolRegistry->listTools(),
            'grade_tool_names' => McpToolRegistry::GRADE_TOOLS,
            'new_plain_token' => $isPrefetch ? null : $newPlainToken,
            'new_token_name' => $isPrefetch ? null : $newTokenName,
            'endpoint_url' => 'https://academie.lerocher.fr/mcp',
        ]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');

        return $response;
    }

    #[Route('/token/create', name: 'admin_mcp_token_create', methods: ['POST'])]
    public function createToken(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('ac_mcp_token_create', (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        $name = trim((string) $request->request->get('name', 'Agent')) ?: 'Agent';
        $scope = (string) $request->request->get('scope', 'operator');
        $role = $scope === 'grades_operator'
            ? McpApiToken::ROLE_MCP_GRADES_OPERATOR
            : McpApiToken::ROLE_MCP_OPERATOR;
        $created = $this->authService->createToken($name, $role);

        $request->getSession()->set('ac_mcp_new_plain_token', $created['plain_token']);
        $request->getSession()->set('ac_mcp_new_token_name', $created['token']->getName());
        $this->addFlash('success', sprintf('Clé API générée pour « %s » (%s). Copiez-la maintenant, elle ne sera plus affichée.', $created['token']->getName(), $created['token']->getScopeLabel()));

        return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/token/{id}/scope', name: 'admin_mcp_token_scope', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function updateTokenScope(int $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('ac_mcp_token_scope_' . $id, (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        $token = $this->tokenRepository->find($id);
        if (!$token instanceof McpApiToken || !$token->isActive()) {
            $this->addFlash('error', 'Clé active introuvable.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        $scope = (string) $request->request->get('scope', 'operator');
        $newRole = $scope === 'grades_operator'
            ? McpApiToken::ROLE_MCP_GRADES_OPERATOR
            : McpApiToken::ROLE_MCP_OPERATOR;

        $token->setRole($newRole);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Périmètre de la clé « %s » mis à jour : %s.', $token->getName(), $token->getScopeLabel()));

        return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/token/{id}/rotate', name: 'admin_mcp_token_rotate', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function rotateToken(int $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('ac_mcp_token_rotate_' . $id, (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        $token = $this->tokenRepository->find($id);
        if (!$token instanceof McpApiToken) {
            $this->addFlash('error', 'Clé introuvable.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        $rotated = $this->authService->rotateToken($token);
        $request->getSession()->set('ac_mcp_new_plain_token', $rotated['plain_token']);
        $request->getSession()->set('ac_mcp_new_token_name', $rotated['token']->getName());
        $this->addFlash('success', sprintf('Clé « %s » régénérée. L\'ancienne clé est immédiatement révoquée.', $rotated['token']->getName()));

        return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/token/{id}/revoke', name: 'admin_mcp_token_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function revokeToken(int $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('ac_mcp_token_revoke_' . $id, (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        $token = $this->tokenRepository->find($id);
        if ($token instanceof McpApiToken) {
            $this->authService->revokeToken($token);
            $this->addFlash('success', sprintf('Clé « %s » révoquée.', $token->getName()));
        }

        return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/token/{id}/delete', name: 'admin_mcp_token_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function deleteToken(int $id, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('ac_mcp_token_delete_' . $id, (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        $token = $this->tokenRepository->find($id);
        if (!$token instanceof McpApiToken) {
            $this->addFlash('error', 'Clé introuvable.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        if (!$this->authService->deleteRevokedToken($token)) {
            $this->addFlash('error', 'Impossible de supprimer une clé active. Révoquez-la d\'abord.');
        } else {
            $this->addFlash('success', sprintf('Clé révoquée « %s » supprimée.', $token->getName()));
        }

        return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/tokens/purge-revoked', name: 'admin_mcp_tokens_purge_revoked', methods: ['POST'])]
    public function purgeRevokedTokens(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('ac_mcp_tokens_purge_revoked', (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
        }

        $deleted = $this->authService->purgeRevokedTokens();
        $this->addFlash('success', sprintf('%d clé%s révoquée%s supprimée%s.', $deleted, $deleted > 1 ? 's' : '', $deleted > 1 ? 's' : '', $deleted > 1 ? 's' : ''));

        return $this->redirectToRoute('admin_mcp_index', [], Response::HTTP_SEE_OTHER);
    }
}
