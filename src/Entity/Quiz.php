<?php

declare(strict_types=1);

namespace App\Entity;

use App\Entity\Trait\DateTimeAble;
use App\Repository\QuizRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: QuizRepository::class)]
#[ORM\HasLifecycleCallbacks]
class Quiz
{
    use DateTimeAble;

    public const TYPE_QUIZ = 'quiz';
    public const TYPE_HOMEWORK = 'homework';
    public const TYPE_EXAM = 'exam';
    public const TYPE_DEFENSE = 'defense';

    public const TYPES = [self::TYPE_QUIZ, self::TYPE_HOMEWORK, self::TYPE_EXAM, self::TYPE_DEFENSE];

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_ARCHIVED];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $title = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(length: 20, options: ['default' => self::TYPE_QUIZ])]
    private string $type = self::TYPE_QUIZ;

    #[ORM\Column(length: 20, options: ['default' => self::STATUS_PUBLISHED])]
    private string $status = self::STATUS_PUBLISHED;

    #[ORM\ManyToOne(inversedBy: 'quizzes')]
    private ?Lesson $lesson = null;

    #[ORM\ManyToOne(inversedBy: 'quizzes')]
    private ?Module $module = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Course $course = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Cohort $cohort = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $passingScorePercent = 60;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $maxAttempts = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $dueAt = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $isRequiredForCompletion = false;

    #[ORM\Column(options: ['default' => false])]
    private bool $publishEvaluation = false;

    #[ORM\Column(type: Types::FLOAT, options: ['default' => 20.0])]
    private float $evaluationMaxScore = 20.0;

    #[ORM\OneToMany(mappedBy: 'quiz', targetEntity: QuizQuestion::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $questions;

    #[ORM\OneToMany(mappedBy: 'quiz', targetEntity: QuizAttempt::class, cascade: ['remove'], orphanRemoval: true)]
    private Collection $attempts;

    public function __construct()
    {
        $this->questions = new ArrayCollection();
        $this->attempts = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = in_array($type, self::TYPES, true) ? $type : self::TYPE_QUIZ;

        return $this;
    }

    public function getTypeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_HOMEWORK => 'Devoir',
            self::TYPE_EXAM => 'Examen',
            self::TYPE_DEFENSE => 'Soutenance',
            default => 'Quiz / Partiel',
        };
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = in_array($status, self::STATUSES, true) ? $status : self::STATUS_DRAFT;

        return $this;
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED;
    }

    public function getLesson(): ?Lesson
    {
        return $this->lesson;
    }

    public function setLesson(?Lesson $lesson): static
    {
        $this->lesson = $lesson;

        return $this;
    }

    public function getModule(): ?Module
    {
        return $this->module;
    }

    public function setModule(?Module $module): static
    {
        $this->module = $module;

        return $this;
    }

    public function getCourse(): ?Course
    {
        return $this->course;
    }

    public function setCourse(?Course $course): static
    {
        $this->course = $course;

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

    public function getPassingScorePercent(): ?int
    {
        return $this->passingScorePercent;
    }

    public function setPassingScorePercent(?int $passingScorePercent): static
    {
        $this->passingScorePercent = $passingScorePercent;

        return $this;
    }

    public function getMaxAttempts(): ?int
    {
        return $this->maxAttempts;
    }

    public function setMaxAttempts(?int $maxAttempts): static
    {
        $this->maxAttempts = $maxAttempts !== null && $maxAttempts > 0 ? $maxAttempts : null;

        return $this;
    }

    public function getDueAt(): ?\DateTimeImmutable
    {
        return $this->dueAt;
    }

    public function setDueAt(?\DateTimeImmutable $dueAt): static
    {
        $this->dueAt = $dueAt;

        return $this;
    }

    public function isRequiredForCompletion(): bool
    {
        return $this->isRequiredForCompletion;
    }

    public function setIsRequiredForCompletion(bool $isRequiredForCompletion): static
    {
        $this->isRequiredForCompletion = $isRequiredForCompletion;

        return $this;
    }

    public function isPublishEvaluation(): bool
    {
        return $this->publishEvaluation;
    }

    public function setPublishEvaluation(bool $publishEvaluation): static
    {
        $this->publishEvaluation = $publishEvaluation;

        return $this;
    }

    public function getEvaluationMaxScore(): float
    {
        return $this->evaluationMaxScore;
    }

    public function setEvaluationMaxScore(float $evaluationMaxScore): static
    {
        $this->evaluationMaxScore = $evaluationMaxScore > 0 ? $evaluationMaxScore : 20.0;

        return $this;
    }

    public function getTotalPoints(): float
    {
        $sum = 0.0;
        foreach ($this->questions as $question) {
            $sum += $question->getPoints();
        }

        return $sum;
    }

    public function hasManualQuestions(): bool
    {
        foreach ($this->questions as $question) {
            if ($question->requiresManualGrading()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, QuizQuestion>
     */
    public function getQuestions(): Collection
    {
        return $this->questions;
    }

    public function addQuestion(QuizQuestion $question): static
    {
        if (!$this->questions->contains($question)) {
            $this->questions->add($question);
            $question->setQuiz($this);
        }

        return $this;
    }

    public function removeQuestion(QuizQuestion $question): static
    {
        if ($this->questions->removeElement($question)) {
            if ($question->getQuiz() === $this) {
                $question->setQuiz(null);
            }
        }

        return $this;
    }

    /**
     * @return Collection<int, QuizAttempt>
     */
    public function getAttempts(): Collection
    {
        return $this->attempts;
    }
}
