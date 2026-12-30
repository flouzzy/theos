<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Evaluation;
use App\Entity\Quiz;
use App\Entity\QuizAnswer;
use App\Entity\QuizAttempt;
use App\Entity\QuizQuestion;
use App\Entity\User;
use App\Repository\QuizAttemptRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Handles student quiz/homework draft autosave, deterministic auto-grading of closed questions,
 * teacher SpeedGrader manual scoring, automatic Evaluation synchronization, XP rewards, and notifications.
 */
final class QuizGradingService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly QuizAttemptRepository $attemptRepository,
        private readonly GamificationService $gamificationService,
        private readonly NotificationService $notificationService,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function getOrCreateDraftAttempt(User $user, Quiz $quiz): QuizAttempt
    {
        $draft = $this->attemptRepository->findInProgress($user, $quiz);
        if ($draft instanceof QuizAttempt) {
            return $draft;
        }

        $previousCount = $this->attemptRepository->countSubmittedForUserAndQuiz($user, $quiz);
        $attempt = new QuizAttempt();
        $attempt->setQuiz($quiz);
        $attempt->setUser($user);
        $attempt->setCohort($quiz->getCohort() ?: $user->getCurrentCohort());
        $attempt->setAttemptNumber($previousCount + 1);
        $attempt->setStatus(QuizAttempt::STATUS_IN_PROGRESS);
        $attempt->setMaxScore($quiz->getTotalPoints());

        $this->em->persist($attempt);
        $this->em->flush();

        return $attempt;
    }

    /**
     * Persists student answers in draft mode without grading.
     *
     * @param array<int|string, mixed> $answersPayload keyed by question ID
     * @param array<int, string>       $uploadedFiles  keyed by question ID
     */
    public function saveDraftAnswers(QuizAttempt $attempt, array $answersPayload, array $uploadedFiles = []): void
    {
        $quiz = $attempt->getQuiz();
        if (!$quiz instanceof Quiz || $attempt->getStatus() !== QuizAttempt::STATUS_IN_PROGRESS) {
            return;
        }

        foreach ($quiz->getQuestions() as $question) {
            $qid = $question->getId();
            if ($qid === null) {
                continue;
            }

            $answer = $attempt->getAnswerForQuestion($question);
            if (!$answer instanceof QuizAnswer) {
                $answer = new QuizAnswer();
                $answer->setQuestion($question);
                $answer->setMaxPoints($question->getPoints());
                $attempt->addAnswer($answer);
            }

            $raw = $answersPayload[$qid] ?? $answersPayload[(string) $qid] ?? null;

            if ($question->getType() === QuizQuestion::TYPE_FILL_IN_THE_BLANK) {
                $blanks = is_array($raw) ? array_values(array_map(static fn (mixed $v): string => trim((string) $v), $raw)) : [];
                $encoded = json_encode($blanks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $answer->setTextAnswer(is_string($encoded) ? $encoded : '[]');
            } elseif ($question->isAutoGraded()) {
                $selected = $this->normalizeOptionIds($raw);
                $answer->setSelectedOptionIds($selected);
            } else {
                if (is_string($raw)) {
                    $answer->setTextAnswer(trim($raw));
                }
                if (isset($uploadedFiles[$qid])) {
                    $answer->setFilePath($uploadedFiles[$qid]);
                }
            }
        }

        $attempt->setMaxScore($quiz->getTotalPoints());
        $this->em->flush();
    }

    /**
     * Submits an attempt, auto-grades all closed questions, and either completes grading immediately
     * or places the attempt in the teacher review queue if any open/manual question is present.
     *
     * @param array<int|string, mixed> $answersPayload
     * @param array<int, string>       $uploadedFiles
     */
    public function submitAttempt(QuizAttempt $attempt, array $answersPayload, array $uploadedFiles = []): QuizAttempt
    {
        $this->saveDraftAnswers($attempt, $answersPayload, $uploadedFiles);

        $quiz = $attempt->getQuiz();
        if (!$quiz instanceof Quiz) {
            return $attempt;
        }

        $autoScore = 0.0;
        $maxScore = 0.0;
        $hasManualQuestions = false;

        foreach ($quiz->getQuestions() as $question) {
            $points = $question->getPoints();
            $maxScore += $points;

            $answer = $attempt->getAnswerForQuestion($question);
            if (!$answer instanceof QuizAnswer) {
                $answer = new QuizAnswer();
                $answer->setQuestion($question);
                $answer->setMaxPoints($points);
                $attempt->addAnswer($answer);
            }
            $answer->setMaxPoints($points);

            if ($question->getType() === QuizQuestion::TYPE_FILL_IN_THE_BLANK) {
                $decoded = json_decode((string) ($answer->getTextAnswer() ?? '[]'), true);
                $studentBlanks = is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
                $result = $this->gradeFillInTheBlankQuestion($question, $studentBlanks);
                $answer->setIsAutoGraded(true);
                $answer->setIsCorrect($result['is_correct']);
                $answer->setAwardedPoints($result['points']);
                $autoScore += $result['points'];
            } elseif ($question->isAutoGraded()) {
                $result = $this->gradeAutoQuestion($question, $answer->getSelectedOptionIds() ?? []);
                $answer->setIsAutoGraded(true);
                $answer->setIsCorrect($result['is_correct']);
                $answer->setAwardedPoints($result['points']);
                $autoScore += $result['points'];
            } else {
                $hasManualQuestions = true;
                $answer->setIsAutoGraded(false);
                $answer->setIsCorrect(null);
                $answer->setAwardedPoints(null);
            }
        }

        $attempt->setAutoScore(round($autoScore, 2));
        $attempt->setMaxScore(round($maxScore, 2));
        $attempt->setSubmittedAt(new \DateTimeImmutable());

        if (!$hasManualQuestions) {
            $attempt->setManualScore(0.0);
            $attempt->setTotalScore(round($autoScore, 2));
            $attempt->setStatus(QuizAttempt::STATUS_GRADED);
            $attempt->setGradedAt(new \DateTimeImmutable());
            $this->em->flush();

            $this->syncEvaluationIfEnabled($attempt);
            $this->rewardStudent($attempt);
        } else {
            $attempt->setTotalScore(round($autoScore, 2));
            $attempt->setStatus(QuizAttempt::STATUS_PENDING_REVIEW);
            $this->em->flush();

            $student = $attempt->getUser();
            if ($student instanceof User) {
                $this->gamificationService->addXp($student, 10, 'Devoir soumis : ' . (string) $quiz->getTitle());
            }
        }

        return $attempt;
    }

    /**
     * Teacher SpeedGrader finalization: records manual scores + per-question & global feedback,
     * computes final total score, syncs Evaluation (/20), awards XP, and notifies the student.
     *
     * @param array<int|string, float|int|string> $manualPointsByAnswerId
     * @param array<int|string, string>           $feedbackByAnswerId
     */
    public function finalizeManualGrading(
        QuizAttempt $attempt,
        User $grader,
        array $manualPointsByAnswerId,
        array $feedbackByAnswerId,
        ?string $globalFeedback,
    ): QuizAttempt {
        $manualScore = 0.0;
        $autoScore = 0.0;
        $maxScore = 0.0;

        foreach ($attempt->getAnswers() as $answer) {
            $question = $answer->getQuestion();
            if (!$question instanceof QuizQuestion) {
                continue;
            }
            $maxPts = $question->getPoints();
            $answer->setMaxPoints($maxPts);
            $maxScore += $maxPts;

            $aid = $answer->getId();
            if ($aid !== null && array_key_exists($aid, $feedbackByAnswerId)) {
                $fb = trim((string) $feedbackByAnswerId[$aid]);
                $answer->setTeacherFeedback($fb !== '' ? $fb : null);
            }

            if ($question->isAutoGraded()) {
                $autoScore += (float) ($answer->getAwardedPoints() ?? 0.0);
            } else {
                $rawPts = $aid !== null ? ($manualPointsByAnswerId[$aid] ?? $answer->getAwardedPoints() ?? 0.0) : 0.0;
                $clamped = max(0.0, min($maxPts, round((float) $rawPts, 2)));
                $answer->setAwardedPoints($clamped);
                $answer->setIsCorrect($clamped >= ($maxPts * 0.5));
                $manualScore += $clamped;
            }
        }

        $attempt->setAutoScore(round($autoScore, 2));
        $attempt->setManualScore(round($manualScore, 2));
        $attempt->setTotalScore(round($autoScore + $manualScore, 2));
        $attempt->setMaxScore(round($maxScore, 2));
        $attempt->setGlobalFeedback($globalFeedback !== null && trim($globalFeedback) !== '' ? trim($globalFeedback) : null);
        $attempt->setGradedBy($grader);
        $attempt->setGradedAt(new \DateTimeImmutable());
        $attempt->setStatus(QuizAttempt::STATUS_GRADED);

        $this->em->flush();

        $this->syncEvaluationIfEnabled($attempt);
        $this->rewardStudent($attempt);
        $this->notifyStudentGraded($attempt);

        return $attempt;
    }

    /**
     * Pure deterministic grading logic for single_choice, multiple_choice, and true_false questions.
     *
     * @param list<int> $selectedIds
     * @return array{is_correct: bool, points: float}
     */
    public function gradeAutoQuestion(QuizQuestion $question, array $selectedIds): array
    {
        $correctIds = [];
        foreach ($question->getOptions() as $option) {
            if ($option->isCorrect() && $option->getId() !== null) {
                $correctIds[] = $option->getId();
            }
        }

        sort($correctIds);
        $selectedUnique = array_values(array_unique(array_map('intval', $selectedIds)));
        sort($selectedUnique);

        if ($correctIds === []) {
            return ['is_correct' => false, 'points' => 0.0];
        }

        if ($selectedUnique === $correctIds) {
            return ['is_correct' => true, 'points' => $question->getPoints()];
        }

        // Partial credit for multiple_choice when at least one correct option is selected and zero wrong options
        if ($question->getType() === QuizQuestion::TYPE_MULTIPLE_CHOICE && $selectedUnique !== []) {
            $wrongSelected = array_diff($selectedUnique, $correctIds);
            if ($wrongSelected === []) {
                $ratio = count($selectedUnique) / count($correctIds);

                return ['is_correct' => false, 'points' => round($question->getPoints() * $ratio, 2)];
            }
        }

        return ['is_correct' => false, 'points' => 0.0];
    }

    /**
     * Deterministic accent/case-insensitive grading for fill_in_the_blank questions.
     *
     * @param list<string> $studentBlanks
     * @return array{is_correct: bool, points: float, matches: list<bool>}
     */
    public function gradeFillInTheBlankQuestion(QuizQuestion $question, array $studentBlanks): array
    {
        $expectedBlanks = $question->extractBlanks();
        $totalBlanks = count($expectedBlanks);
        if ($totalBlanks === 0) {
            return ['is_correct' => false, 'points' => 0.0, 'matches' => []];
        }

        $correctCount = 0;
        $matches = [];
        foreach ($expectedBlanks as $idx => $acceptedList) {
            $given = $this->normalizeBlankValue($studentBlanks[$idx] ?? '');
            $matched = false;
            if ($given !== '') {
                foreach ($acceptedList as $accepted) {
                    if ($given === $this->normalizeBlankValue($accepted)) {
                        $matched = true;
                        break;
                    }
                }
            }
            $matches[] = $matched;
            if ($matched) {
                $correctCount++;
            }
        }

        $ratio = $correctCount / $totalBlanks;

        return [
            'is_correct' => $correctCount === $totalBlanks,
            'points' => round($question->getPoints() * $ratio, 2),
            'matches' => $matches,
        ];
    }

    private function normalizeBlankValue(string $value): string
    {
        $clean = mb_strtolower(trim($value), 'UTF-8');
        $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
        if (class_exists(\Transliterator::class)) {
            $tr = \Transliterator::create('NFD; [:Nonspacing Mark:] Remove; NFC');
            if ($tr !== null) {
                $translit = $tr->transliterate($clean);
                if (is_string($translit)) {
                    $clean = $translit;
                }
            }
        }

        return $clean;
    }

    private function syncEvaluationIfEnabled(QuizAttempt $attempt): void
    {
        $quiz = $attempt->getQuiz();
        $student = $attempt->getUser();
        if (!$quiz instanceof Quiz || !$student instanceof User || !$quiz->isPublishEvaluation()) {
            return;
        }

        $scale = $quiz->getEvaluationMaxScore();
        $normalized = $attempt->getNormalizedScore($scale);

        $evaluation = $attempt->getEvaluation();
        if (!$evaluation instanceof Evaluation) {
            $evaluation = new Evaluation();
            $evaluation->setUser($student);
            $evaluation->setCohort($attempt->getCohort() ?: $student->getCurrentCohort());
            $this->em->persist($evaluation);
            $attempt->setEvaluation($evaluation);
        }

        $evaluation->setQuiz($quiz);
        $evaluation->setStatus(Evaluation::STATUS_VALIDATED);
        $evaluation->setTitle((string) $quiz->getTitle());
        $evaluation->setScore($normalized);
        $evaluation->setMaxScore($scale);
        $evaluation->setFeedback($attempt->getGlobalFeedback() ?: sprintf(
            'Note calculée automatiquement depuis « %s » (%s / %s pts).',
            (string) $quiz->getTitle(),
            rtrim(rtrim(number_format($attempt->getTotalScore(), 2, '.', ''), '0'), '.'),
            rtrim(rtrim(number_format($attempt->getMaxScore(), 2, '.', ''), '0'), '.')
        ));

        $this->em->flush();
    }

    private function rewardStudent(QuizAttempt $attempt): void
    {
        $student = $attempt->getUser();
        $quiz = $attempt->getQuiz();
        if (!$student instanceof User || !$quiz instanceof Quiz) {
            return;
        }

        $xp = max(5, (int) round(($attempt->getPercentage() / 100) * 25));
        $this->gamificationService->addXp($student, $xp, sprintf('%s : %s', $quiz->getTypeLabel(), (string) $quiz->getTitle()));
    }

    private function notifyStudentGraded(QuizAttempt $attempt): void
    {
        $student = $attempt->getUser();
        $quiz = $attempt->getQuiz();
        if (!$student instanceof User || !$quiz instanceof Quiz || $attempt->getId() === null) {
            return;
        }

        try {
            $resultUrl = $this->urlGenerator->generate(
                'quiz_attempt_result',
                ['id' => $attempt->getId()],
                UrlGeneratorInterface::ABSOLUTE_URL
            );
            $scale = $quiz->isPublishEvaluation() ? $quiz->getEvaluationMaxScore() : $attempt->getMaxScore();
            $displayScore = $quiz->isPublishEvaluation()
                ? $attempt->getNormalizedScore($scale)
                : $attempt->getTotalScore();

            $this->notificationService->addNotification(
                $student,
                'Correction disponible',
                sprintf(
                    'Votre copie pour « %s » a été corrigée (%s / %s). Consultez les commentaires de votre enseignant.',
                    (string) $quiz->getTitle(),
                    (string) $displayScore,
                    (string) $scale
                ),
                $resultUrl
            );
        } catch (\Throwable $e) {
            $this->logger->error('Failed to notify student of graded quiz attempt: ' . $e->getMessage(), [
                'attempt_id' => $attempt->getId(),
            ]);
        }
    }

    /** @return list<int> */
    private function normalizeOptionIds(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values(array_filter(array_map('intval', $raw), static fn (int $v): bool => $v > 0));
        }
        if (is_numeric($raw) && (int) $raw > 0) {
            return [(int) $raw];
        }

        return [];
    }
}
