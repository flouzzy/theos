<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\QuizQuestionRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: QuizQuestionRepository::class)]
class QuizQuestion
{
    public const TYPE_SINGLE_CHOICE = 'single_choice';
    public const TYPE_MULTIPLE_CHOICE = 'multiple_choice';
    public const TYPE_TRUE_FALSE = 'true_false';
    public const TYPE_SHORT_TEXT = 'short_text';
    public const TYPE_OPEN_ENDED = 'open_ended';
    public const TYPE_FILE_UPLOAD = 'file_upload';

    public const TYPES = [
        self::TYPE_SINGLE_CHOICE,
        self::TYPE_MULTIPLE_CHOICE,
        self::TYPE_TRUE_FALSE,
        self::TYPE_SHORT_TEXT,
        self::TYPE_OPEN_ENDED,
        self::TYPE_FILE_UPLOAD,
    ];

    public const AUTO_GRADED_TYPES = [
        self::TYPE_SINGLE_CHOICE,
        self::TYPE_MULTIPLE_CHOICE,
        self::TYPE_TRUE_FALSE,
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: Types::TEXT)]
    private ?string $text = null;

    #[ORM\Column(length: 30, options: ['default' => self::TYPE_SINGLE_CHOICE])]
    private string $type = self::TYPE_SINGLE_CHOICE;

    #[ORM\Column(type: Types::FLOAT, options: ['default' => 1.0])]
    private float $points = 1.0;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    private int $position = 0;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $explanation = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $gradingRubric = null;

    #[ORM\Column(options: ['default' => true])]
    private bool $isRequired = true;

    #[ORM\ManyToOne(inversedBy: 'questions')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Quiz $quiz = null;

    #[ORM\OneToMany(mappedBy: 'question', targetEntity: QuizOption::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $options;

    public function __construct()
    {
        $this->options = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(string $text): static
    {
        $this->text = $text;

        return $this;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(string $type): static
    {
        $this->type = in_array($type, self::TYPES, true) ? $type : self::TYPE_SINGLE_CHOICE;

        return $this;
    }

    public function isAutoGraded(): bool
    {
        return in_array($this->type, self::AUTO_GRADED_TYPES, true);
    }

    public function requiresManualGrading(): bool
    {
        return !$this->isAutoGraded();
    }

    public function getTypeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_MULTIPLE_CHOICE => 'Choix multiple',
            self::TYPE_TRUE_FALSE => 'Vrai / Faux',
            self::TYPE_SHORT_TEXT => 'Réponse courte',
            self::TYPE_OPEN_ENDED => 'Question ouverte',
            self::TYPE_FILE_UPLOAD => 'Fichier ou lien',
            default => 'Choix unique',
        };
    }

    public function getPoints(): float
    {
        return $this->points;
    }

    public function setPoints(float $points): static
    {
        $this->points = max(0.5, $points);

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = max(0, $position);

        return $this;
    }

    public function getExplanation(): ?string
    {
        return $this->explanation;
    }

    public function setExplanation(?string $explanation): static
    {
        $this->explanation = $explanation;

        return $this;
    }

    public function getGradingRubric(): ?string
    {
        return $this->gradingRubric;
    }

    public function setGradingRubric(?string $gradingRubric): static
    {
        $this->gradingRubric = $gradingRubric;

        return $this;
    }

    public function isRequired(): bool
    {
        return $this->isRequired;
    }

    public function setIsRequired(bool $isRequired): static
    {
        $this->isRequired = $isRequired;

        return $this;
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

    /**
     * @return Collection<int, QuizOption>
     */
    public function getOptions(): Collection
    {
        return $this->options;
    }

    public function addOption(QuizOption $option): static
    {
        if (!$this->options->contains($option)) {
            $this->options->add($option);
            $option->setQuestion($this);
        }

        return $this;
    }

    public function removeOption(QuizOption $option): static
    {
        if ($this->options->removeElement($option)) {
            if ($option->getQuestion() === $this) {
                $option->setQuestion(null);
            }
        }

        return $this;
    }
}
