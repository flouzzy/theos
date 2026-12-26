<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\QuizAnswerRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: QuizAnswerRepository::class)]
#[ORM\Table(name: 'quiz_answer')]
class QuizAnswer
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'answers')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?QuizAttempt $attempt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?QuizQuestion $question = null;

    /** @var list<int>|null */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $selectedOptionIds = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $textAnswer = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $filePath = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $isAutoGraded = false;

    #[ORM\Column(nullable: true)]
    private ?bool $isCorrect = null;

    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    private ?float $awardedPoints = null;

    #[ORM\Column(type: Types::FLOAT, options: ['default' => 1.0])]
    private float $maxPoints = 1.0;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $teacherFeedback = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAttempt(): ?QuizAttempt
    {
        return $this->attempt;
    }

    public function setAttempt(?QuizAttempt $attempt): static
    {
        $this->attempt = $attempt;

        return $this;
    }

    public function getQuestion(): ?QuizQuestion
    {
        return $this->question;
    }

    public function setQuestion(?QuizQuestion $question): static
    {
        $this->question = $question;

        return $this;
    }

    /** @return list<int>|null */
    public function getSelectedOptionIds(): ?array
    {
        return $this->selectedOptionIds;
    }

    /** @param list<int>|null $selectedOptionIds */
    public function setSelectedOptionIds(?array $selectedOptionIds): static
    {
        $this->selectedOptionIds = $selectedOptionIds;

        return $this;
    }

    public function getTextAnswer(): ?string
    {
        return $this->textAnswer;
    }

    public function setTextAnswer(?string $textAnswer): static
    {
        $this->textAnswer = $textAnswer;

        return $this;
    }

    public function getFilePath(): ?string
    {
        return $this->filePath;
    }

    public function setFilePath(?string $filePath): static
    {
        $this->filePath = $filePath;

        return $this;
    }

    public function isAutoGraded(): bool
    {
        return $this->isAutoGraded;
    }

    public function setIsAutoGraded(bool $isAutoGraded): static
    {
        $this->isAutoGraded = $isAutoGraded;

        return $this;
    }

    public function isCorrect(): ?bool
    {
        return $this->isCorrect;
    }

    public function setIsCorrect(?bool $isCorrect): static
    {
        $this->isCorrect = $isCorrect;

        return $this;
    }

    public function getAwardedPoints(): ?float
    {
        return $this->awardedPoints;
    }

    public function setAwardedPoints(?float $awardedPoints): static
    {
        $this->awardedPoints = $awardedPoints !== null ? max(0.0, $awardedPoints) : null;

        return $this;
    }

    public function getMaxPoints(): float
    {
        return $this->maxPoints;
    }

    public function setMaxPoints(float $maxPoints): static
    {
        $this->maxPoints = max(0.0, $maxPoints);

        return $this;
    }

    public function getTeacherFeedback(): ?string
    {
        return $this->teacherFeedback;
    }

    public function setTeacherFeedback(?string $teacherFeedback): static
    {
        $this->teacherFeedback = $teacherFeedback;

        return $this;
    }
}
