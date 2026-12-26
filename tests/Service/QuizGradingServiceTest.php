<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\QuizOption;
use App\Entity\QuizQuestion;
use App\Repository\QuizAttemptRepository;
use App\Service\GamificationService;
use App\Service\NotificationService;
use App\Service\QuizGradingService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class QuizGradingServiceTest extends TestCase
{
    private QuizGradingService $service;

    protected function setUp(): void
    {
        $this->service = new QuizGradingService(
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(QuizAttemptRepository::class),
            $this->createMock(GamificationService::class),
            $this->createMock(NotificationService::class),
            $this->createMock(UrlGeneratorInterface::class),
            $this->createMock(LoggerInterface::class),
        );
    }

    public function testSingleChoiceExactMatchAwardsFullPoints(): void
    {
        $question = $this->buildQuestion(QuizQuestion::TYPE_SINGLE_CHOICE, 2.0, [
            [10, 'Option A', true],
            [11, 'Option B', false],
        ]);

        $res = $this->service->gradeAutoQuestion($question, [10]);
        self::assertTrue($res['is_correct']);
        self::assertSame(2.0, $res['points']);

        $wrong = $this->service->gradeAutoQuestion($question, [11]);
        self::assertFalse($wrong['is_correct']);
        self::assertSame(0.0, $wrong['points']);
    }

    public function testMultipleChoiceSupportsPartialCreditWithoutWrongOptions(): void
    {
        $question = $this->buildQuestion(QuizQuestion::TYPE_MULTIPLE_CHOICE, 4.0, [
            [1, 'Correct 1', true],
            [2, 'Correct 2', true],
            [3, 'Wrong', false],
        ]);

        $exact = $this->service->gradeAutoQuestion($question, [1, 2]);
        self::assertTrue($exact['is_correct']);
        self::assertSame(4.0, $exact['points']);

        $partial = $this->service->gradeAutoQuestion($question, [1]);
        self::assertFalse($partial['is_correct']);
        self::assertSame(2.0, $partial['points']);

        $withWrong = $this->service->gradeAutoQuestion($question, [1, 3]);
        self::assertFalse($withWrong['is_correct']);
        self::assertSame(0.0, $withWrong['points']);
    }

    /**
     * @param list<array{0: int, 1: string, 2: bool}> $optionsSpec
     */
    private function buildQuestion(string $type, float $points, array $optionsSpec): QuizQuestion
    {
        $question = new QuizQuestion();
        $question->setText('Question test');
        $question->setType($type);
        $question->setPoints($points);

        $idProp = new \ReflectionProperty(QuizOption::class, 'id');
        foreach ($optionsSpec as [$id, $text, $isCorrect]) {
            $opt = new QuizOption();
            $opt->setText($text);
            $opt->setIsCorrect($isCorrect);
            $idProp->setValue($opt, $id);
            $question->addOption($opt);
        }

        return $question;
    }
}
