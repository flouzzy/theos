<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\McpApiTokenRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: McpApiTokenRepository::class)]
#[ORM\Table(name: 'mcp_api_token')]
#[ORM\UniqueConstraint(name: 'uniq_mcp_api_token_hash', columns: ['token_hash'])]
class McpApiToken
{
    public const ROLE_MCP_OPERATOR = 'ROLE_MCP_OPERATOR';
    public const ROLE_MCP_GRADES_OPERATOR = 'ROLE_MCP_GRADES_OPERATOR';

    public const ROLES = [
        self::ROLE_MCP_OPERATOR,
        self::ROLE_MCP_GRADES_OPERATOR,
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 120)]
    private string $name;

    #[ORM\Column(length: 24)]
    private string $tokenPrefix;

    #[ORM\Column(length: 64)]
    private string $tokenHash;

    #[ORM\Column(length: 64)]
    private string $role = self::ROLE_MCP_OPERATOR;

    #[ORM\Column]
    private bool $isActive = true;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $revokedAt = null;

    public function __construct(string $name, string $tokenPrefix, string $tokenHash, string $role = self::ROLE_MCP_OPERATOR)
    {
        $this->name = mb_substr(trim($name), 0, 120) ?: 'Client MCP';
        $this->tokenPrefix = mb_substr($tokenPrefix, 0, 24);
        $this->tokenHash = $tokenHash;
        $this->role = $role;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTokenPrefix(): string
    {
        return $this->tokenPrefix;
    }

    public function getTokenHash(): string
    {
        return $this->tokenHash;
    }

    public function getRole(): string
    {
        return $this->role;
    }

    public function setRole(string $role): static
    {
        $this->role = in_array($role, self::ROLES, true) ? $role : self::ROLE_MCP_OPERATOR;

        return $this;
    }

    public function hasGradesAccess(): bool
    {
        return $this->role === self::ROLE_MCP_GRADES_OPERATOR;
    }

    public function getScopeLabel(): string
    {
        return match ($this->role) {
            self::ROLE_MCP_GRADES_OPERATOR => 'Opérateur pédagogique + notes',
            default => 'Opérateur pédagogique (sans notes)',
        };
    }

    public function isActive(): bool
    {
        return $this->isActive && $this->revokedAt === null;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?\DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function getRevokedAt(): ?\DateTimeImmutable
    {
        return $this->revokedAt;
    }

    public function markUsed(): static
    {
        $this->lastUsedAt = new \DateTimeImmutable();

        return $this;
    }

    public function revoke(): static
    {
        $this->isActive = false;
        $this->revokedAt = new \DateTimeImmutable();

        return $this;
    }
}
