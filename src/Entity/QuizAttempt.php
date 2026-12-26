<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\QuizAttemptRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: QuizAttemptRepository::class)]
#[ORM\Table(name: 'quiz_attempt')]
#[ORM\Index(name: 'idx_quiz_attempt_status', columns: ['status'])]
#[ORM\Index(name: 'idx_quiz_attempt_user_quiz', columns: ['user_id', 'quiz_id'])]
class QuizAttempt
{
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_PENDING_REVIEW = 'pending_review';
    public const STATUS_GRADED = 'graded';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'attempts')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Quiz $quiz = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Cohort $cohort = null;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 1])]
    private int $attemptNumber = 1;

    #[ORM\Column(length: 24, options: ['default' => self::STATUS_IN_PROGRESS])]
    private string $status = self::STATUS_IN_PROGRESS;

    #[ORM\Column(type: Types::FLOAT, options: ['default' => 0.0])]
    private float $autoScore = 0.0;

    #[ORM\Column(type: Types::FLOAT, options: ['default' => 0.0])]
    private float $manualScore = 0.0;

    #[ORM\Column(type: Types::FLOAT, options: ['default' => 0.0])]
    private float $totalScore = 0.0;

    #[ORM\Column(type: Types::FLOAT, options: ['default' => 0.0])]
    private float $maxScore = 0.0;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $globalFeedback = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $gradedBy = null;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Evaluation $evaluation = null;

    #[ORM\Column]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $submittedAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $gradedAt = null;

    #[ORM\OneToMany(mappedBy: 'attempt', targetEntity: QuizAnswer::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $answers;

    public function __construct()
    {
        $this->startedAt = new \DateTimeImmutable();
        $this->answers = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getQuiz(): ?Quiz
    {
        return $this->quiz;
    }

    public function setQuiz(?Quiz $quiz): static
    {
        $this->quiz = $quiz;

        return $this;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): static
    {
        $this->user = $user;

        return $this;
    }

    public function getCohort(): ?Cohort
    {
        return $this->cohort;
    }

    public function setCohort(?Cohort $cohort): static
    {
        $this->cohort = $cohort;

        return $this;
    }

    public function getAttemptNumber(): int
    {
        return $this->attemptNumber;
    }

    public function setAttemptNumber(int $attemptNumber): static
    {
        $this->attemptNumber = max(1, $attemptNumber);

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function getAutoScore(): float
    {
        return $this->autoScore;
    }

    public function setAutoScore(float $autoScore): static
    {
        $this->autoScore = max(0.0, $autoScore);

        return $this;
    }

    public function getManualScore(): float
    {
        return $this->manualScore;
    }

    public function setManualScore(float $manualScore): static
    {
        $this->manualScore = max(0.0, $manualScore);

        return $this;
    }

    public function getTotalScore(): float
    {
        return $this->totalScore;
    }

    public function setTotalScore(float $totalScore): static
    {
        $this->totalScore = max(0.0, $totalScore);

        return $this;
    }

    public function getMaxScore(): float
    {
        return $this->maxScore;
    }

    public function setMaxScore(float $maxScore): static
    {
        $this->maxScore = max(0.0, $maxScore);

        return $this;
    }

    public function getPercentage(): int
    {
        if ($this->maxScore <= 0.0) {
            return 0;
        }

        return (int) round(($this->totalScore / $this->maxScore) * 100);
    }

    public function getNormalizedScore(float $scale = 20.0): float
    {
        if ($this->maxScore <= 0.0) {
            return 0.0;
        }

        return round(($this->totalScore / $this->maxScore) * $scale, 2);
    }

    public function isPassed(): bool
    {
        $passing = $this->quiz?->getPassingScorePercent();
        if ($passing === null) {
            return $this->status === self::STATUS_GRADED;
        }

        return $this->status === self::STATUS_GRADED && $this->getPercentage() >= $passing;
    }

    public function getGlobalFeedback(): ?string
    {
        return $this->globalFeedback;
    }

    public function setGlobalFeedback(?string $globalFeedback): static
    {
        $this->globalFeedback = $globalFeedback;

        return $this;
    }

    public function getGradedBy(): ?User
    {
        return $this->gradedBy;
    }

    public function setGradedBy(?User $gradedBy): static
    {
        $this->gradedBy = $gradedBy;

        return $this;
    }

    public function getEvaluation(): ?Evaluation
    {
        return $this->evaluation;
    }

    public function setEvaluation(?Evaluation $evaluation): static
    {
        $this->evaluation = $evaluation;

        return $this;
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getSubmittedAt(): ?\DateTimeImmutable
    {
        return $this->submittedAt;
    }

    public function setSubmittedAt(?\DateTimeImmutable $submittedAt): static
    {
        $this->submittedAt = $submittedAt;

        return $this;
    }

    public function getGradedAt(): ?\DateTimeImmutable
    {
        return $this->gradedAt;
    }

    public function setGradedAt(?\DateTimeImmutable $gradedAt): static
    {
        $this->gradedAt = $gradedAt;

        return $this;
    }

    /**
     * @return Collection<int, QuizAnswer>
     */
    public function getAnswers(): Collection
    {
        return $this->answers;
    }

    public function getAnswerForQuestion(QuizQuestion $question): ?QuizAnswer
    {
        foreach ($this->answers as $answer) {
            if ($answer->getQuestion()?->getId() === $question->getId()) {
                return $answer;
            }
        }

        return null;
    }

    public function addAnswer(QuizAnswer $answer): static
    {
        if (!$this->answers->contains($answer)) {
            $this->answers->add($answer);
            $answer->setAttempt($this);
        }

        return $this;
    }
}
