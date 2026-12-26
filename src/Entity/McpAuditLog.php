<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\McpAuditLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: McpAuditLogRepository::class)]
#[ORM\Table(name: 'mcp_audit_log')]
#[ORM\Index(name: 'idx_mcp_audit_created_at', columns: ['created_at'])]
class McpAuditLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: McpApiToken::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?McpApiToken $token = null;

    #[ORM\Column(length: 120)]
    private string $tokenName;

    #[ORM\Column(length: 80)]
    private string $method;

    #[ORM\Column(length: 80, nullable: true)]
    private ?string $toolName = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $argumentsJson = null;

    #[ORM\Column(length: 20)]
    private string $status;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $errorMessage = null;

    #[ORM\Column]
    private int $durationMs = 0;

    #[ORM\Column(length: 64, nullable: true)]
    private ?string $clientIpHash = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        ?McpApiToken $token,
        string $tokenName,
        string $method,
        ?string $toolName,
        ?string $argumentsJson,
        string $status,
        ?string $errorMessage,
        int $durationMs,
        ?string $clientIpHash,
    ) {
        $this->token = $token;
        $this->tokenName = mb_substr($tokenName, 0, 120);
        $this->method = mb_substr($method, 0, 80);
        $this->toolName = $toolName !== null ? mb_substr($toolName, 0, 80) : null;
        $this->argumentsJson = $argumentsJson !== null ? mb_substr($argumentsJson, 0, 4000) : null;
        $this->status = mb_substr($status, 0, 20);
        $this->errorMessage = $errorMessage !== null ? mb_substr($errorMessage, 0, 1000) : null;
        $this->durationMs = max(0, $durationMs);
        $this->clientIpHash = $clientIpHash !== null ? mb_substr($clientIpHash, 0, 64) : null;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getToken(): ?McpApiToken
    {
        return $this->token;
    }

    public function getTokenName(): string
    {
        return $this->tokenName;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getToolName(): ?string
    {
        return $this->toolName;
    }

    public function getArgumentsJson(): ?string
    {
        return $this->argumentsJson;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function getDurationMs(): int
    {
        return $this->durationMs;
    }

    public function getClientIpHash(): ?string
    {
        return $this->clientIpHash;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
