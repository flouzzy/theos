<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\McpGradeAuditLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: McpGradeAuditLogRepository::class)]
#[ORM\Table(name: 'mcp_grade_audit_log')]
#[ORM\Index(name: 'idx_mcp_grade_audit_created_at', columns: ['created_at'])]
#[ORM\Index(name: 'idx_mcp_grade_audit_student_assessment', columns: ['student_id', 'assessment_id'])]
class McpGradeAuditLog
{
    public const RESULT_SUCCESS = 'success';
    public const RESULT_REFUSED = 'refused';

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
    private string $toolName;

    #[ORM\Column(nullable: true)]
    private ?int $studentId = null;

    #[ORM\Column(nullable: true)]
    private ?int $assessmentId = null;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    private ?float $previousValue = null;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    private ?float $newValue = null;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    private ?float $gradeScale = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $previousStatus = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $newStatus = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $source = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reason = null;

    #[ORM\Column(length: 20)]
    private string $result;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $refusalReason = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        ?McpApiToken $token,
        string $tokenName,
        string $toolName,
        ?int $studentId,
        ?int $assessmentId,
        ?float $previousValue,
        ?float $newValue,
        ?float $gradeScale,
        ?string $previousStatus,
        ?string $newStatus,
        ?string $source,
        ?string $reason,
        string $result,
        ?string $refusalReason = null,
    ) {
        $this->token = $token;
        $this->tokenName = mb_substr($tokenName, 0, 120);
        $this->toolName = mb_substr($toolName, 0, 80);
        $this->studentId = $studentId;
        $this->assessmentId = $assessmentId;
        $this->previousValue = $previousValue;
        $this->newValue = $newValue;
        $this->gradeScale = $gradeScale;
        $this->previousStatus = $previousStatus !== null ? mb_substr($previousStatus, 0, 20) : null;
        $this->newStatus = $newStatus !== null ? mb_substr($newStatus, 0, 20) : null;
        $this->source = $source !== null ? mb_substr($source, 0, 255) : null;
        $this->reason = $reason !== null ? mb_substr($reason, 0, 1000) : null;
        $this->result = $result === self::RESULT_SUCCESS ? self::RESULT_SUCCESS : self::RESULT_REFUSED;
        $this->refusalReason = $refusalReason !== null ? mb_substr($refusalReason, 0, 1000) : null;
        $this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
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

    public function getToolName(): string
    {
        return $this->toolName;
    }

    public function getStudentId(): ?int
    {
        return $this->studentId;
    }

    public function getAssessmentId(): ?int
    {
        return $this->assessmentId;
    }

    public function getPreviousValue(): ?float
    {
        return $this->previousValue;
    }

    public function getNewValue(): ?float
    {
        return $this->newValue;
    }

    public function getGradeScale(): ?float
    {
        return $this->gradeScale;
    }

    public function getPreviousStatus(): ?string
    {
        return $this->previousStatus;
    }

    public function getNewStatus(): ?string
    {
        return $this->newStatus;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function getResult(): string
    {
        return $this->result;
    }

    public function getRefusalReason(): ?string
    {
        return $this->refusalReason;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
