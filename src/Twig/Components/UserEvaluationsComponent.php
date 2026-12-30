<?php

namespace App\Twig\Components;

use App\Entity\Cohort;
use App\Entity\Evaluation;
use App\Entity\User;
use App\Repository\CompletionRepository;
use App\Repository\EvaluationRepository;
use App\Repository\ModuleCompletionRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
class UserEvaluationsComponent
{
    use DefaultActionTrait;

    #[LiveProp(writable: true, url: true)]
    public string $typeFilter = 'all';

    #[LiveProp(writable: true)]
    public string $search = '';

    private ?array $evaluationsCache = null;
    private ?array $statsCache = null;

    public function __construct(
        private Security $security,
        private EvaluationRepository $evaluationRepository,
        private ModuleCompletionRepository $moduleCompletionRepository,
        private CompletionRepository $completionRepository
    ) {
    }

    #[LiveAction]
    public function filterByType(#[LiveArg] string $type): void
    {
        $this->typeFilter = $type;
    }

    public function getEvaluations(): array
    {
        if ($this->evaluationsCache !== null) {
            return $this->evaluationsCache;
        }

        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return [];
        }

        $cohort = $user->getCurrentCohort();

        $evaluations = array_merge(
            $this->getEvaluationRecords($user, $cohort),
            $this->getModuleRecords($user, $cohort),
            $this->getLessonRecords($user, $cohort)
        );

        // Sort by date desc
        usort($evaluations, function (array $a, array $b): int {
            $dateA = isset($a['date']) ? $a['date'] : new \DateTimeImmutable('@0');
            $dateB = isset($b['date']) ? $b['date'] : new \DateTimeImmutable('@0');
            return $dateB <=> $dateA;
        });

        $this->evaluationsCache = $evaluations;
        return $evaluations;
    }

    public function getFilteredEvaluations(): array
    {
        $evaluations = $this->getEvaluations();

        if ($this->typeFilter !== 'all') {
            $evaluations = array_filter(
                $evaluations,
                fn(array $eval): bool => ($eval['type'] ?? '') === $this->typeFilter
            );
        }

        $query = trim(mb_strtolower($this->search));
        if ($query !== '') {
            $evaluations = array_filter(
                $evaluations,
                function (array $eval) use ($query): bool {
                    $haystack = mb_strtolower(
                        ($eval['title'] ?? '') . ' ' . ($eval['course'] ?? '') . ' ' . ($eval['feedback'] ?? '')
                    );
                    return str_contains($haystack, $query);
                }
            );
        }

        return array_values($evaluations);
    }

    private function getLessonRecords(User $user, ?Cohort $cohort): array
    {
        $evaluations = [];
        $lessonCompletions = $this->completionRepository->findWithScoreByUser($user);

        foreach ($lessonCompletions as $lc) {
            $lcScore = $lc->getScore();
            if ($lcScore !== null) {
                $lesson = $lc->getLesson();
                $module = $lesson ? $lesson->getModule() : null;
                $courses = $module ? $module->getCourses() : null;
                $lcCourse = $courses ? $courses->first() : null;

                if ($cohort) {
                    if (!$lcCourse || !$cohort->getCourses()->contains($lcCourse)) {
                        continue;
                    }
                }

                $linkRoute = null;
                $linkParams = [];
                if ($lcCourse && $lcCourse->getSlug() && $module && $module->getSlug() && $lesson && $lesson->getId()) {
                    $linkRoute = 'lesson_show';
                    $linkParams = [
                        'courseSlug' => $lcCourse->getSlug(),
                        'moduleSlug' => $module->getSlug(),
                        'lessonId' => $lesson->getId(),
                    ];
                }

                $evaluations[] = [
                    'id' => $lc->getId(),
                    'title' => $lesson ? ($lesson->getTitle() ?? 'Leçon') : 'Leçon',
                    'course' => $module ? ($module->getTitle() ?? 'Leçon') : 'Leçon',
                    'score' => $lcScore,
                    'total' => 20.0,
                    'percentage' => (int) min(100, max(0, round(($lcScore / 20.0) * 100))),
                    'grade' => $this->calculateGrade($lcScore),
                    'date' => $lc->getUpdatedAt() ?? $lc->getCreatedAt(),
                    'duration' => $lesson && $lesson->getDuration() ? ((string)$lesson->getDuration() . ' min') : '10 min',
                    'feedback' => null,
                    'type' => 'lesson',
                    'linkRoute' => $linkRoute,
                    'linkParams' => $linkParams,
                    'linkLabel' => 'Revoir la leçon',
                ];
            }
        }

        return $evaluations;
    }

    private function getModuleRecords(User $user, ?Cohort $cohort): array
    {
        $evaluations = [];
        $moduleCompletions = $this->moduleCompletionRepository->findWithScoreByUser($user);

        foreach ($moduleCompletions as $mc) {
            $mcScore = $mc->getScore();
            if ($mcScore !== null) {
                $module = $mc->getModule();
                $courses = $module ? $module->getCourses() : null;
                $firstCourse = $courses ? $courses->first() : null;

                if ($cohort) {
                    if (!$firstCourse || !$cohort->getCourses()->contains($firstCourse)) {
                        continue;
                    }
                }

                $linkRoute = null;
                $linkParams = [];
                if ($firstCourse && $firstCourse->getSlug()) {
                    $linkRoute = 'course_show';
                    $linkParams = ['slug' => $firstCourse->getSlug()];
                }

                $evaluations[] = [
                    'id' => $mc->getId(),
                    'title' => $module ? ($module->getTitle() ?? 'Module') : 'Module',
                    'course' => $firstCourse ? ($firstCourse->getTitle() ?? 'Module') : 'Module',
                    'score' => $mcScore,
                    'total' => 20.0,
                    'percentage' => (int) min(100, max(0, round(($mcScore / 20.0) * 100))),
                    'grade' => $this->calculateGrade($mcScore),
                    'date' => $mc->getUpdatedAt() ?? $mc->getCreatedAt(),
                    'duration' => '30 min',
                    'feedback' => null,
                    'type' => 'module',
                    'linkRoute' => $linkRoute,
                    'linkParams' => $linkParams,
                    'linkLabel' => 'Voir le cours',
                ];
            }
        }

        return $evaluations;
    }

    private function getEvaluationRecords(User $user, ?Cohort $cohort): array
    {
        $evaluations = [];
        $dbEvaluations = $this->evaluationRepository->findBy(
            ['user' => $user, 'status' => Evaluation::STATUS_VALIDATED],
            ['createdAt' => 'DESC']
        );

        foreach ($dbEvaluations as $eval) {
            if ($cohort && $eval->getCohort() !== null && $eval->getCohort() !== $cohort) {
                continue;
            }

            $maxScore = $eval->getMaxScore();
            if ($maxScore === null || $maxScore == 0.0) {
                $maxScore = 20.0;
            }
            $evalScore = $eval->getScore() ?? 0.0;
            $scaleScore = ($evalScore / $maxScore) * 20.0;

            $cohortTitle = 'Évaluation';
            if ($eval->getCohort()) {
                $cohortTitle = $eval->getCohort()->getTitle() ?? 'Évaluation';
            }

            $evaluations[] = [
                'id' => $eval->getId(),
                'title' => $eval->getTitle() ?? 'Évaluation',
                'course' => $cohortTitle,
                'score' => $evalScore,
                'total' => $maxScore,
                'percentage' => (int) min(100, max(0, round(($evalScore / $maxScore) * 100))),
                'grade' => $this->calculateGrade($scaleScore),
                'date' => $eval->getCreatedAt(),
                'duration' => null,
                'feedback' => $eval->getFeedback(),
                'type' => 'evaluation',
                'linkRoute' => 'evaluation_show',
                'linkParams' => ['id' => $eval->getId()],
                'linkLabel' => 'Voir la note',
            ];
        }

        return $evaluations;
    }

    public function getStats(): array
    {
        if ($this->statsCache !== null) {
            return $this->statsCache;
        }

        $evaluations = $this->getEvaluations();

        $scores = [];
        $passedCount = 0;
        foreach ($evaluations as $eval) {
            if (isset($eval['total']) && (float)$eval['total'] > 0) {
                $scaled = ((float)$eval['score'] / (float)$eval['total']) * 20.0;
                $scores[] = $scaled;
                if ($scaled >= 10.0) {
                    $passedCount++;
                }
            }
        }

        $count = count($scores);
        $average = $count > 0 ? array_sum($scores) / $count : 0.0;
        $bestScore = $count > 0 ? (float) max($scores) : 0.0;
        $successRate = $count > 0 ? (int) round(($passedCount / $count) * 100) : 0;

        $this->statsCache = [
            'average' => round($average, 1),
            'completed' => count($evaluations),
            'best_grade' => $count > 0 ? $this->calculateGrade($bestScore) : '-',
            'success_rate' => $successRate,
        ];

        return $this->statsCache;
    }

    public function calculateGrade(float $score): string
    {
        if ($score >= 18) return 'A+';
        if ($score >= 16) return 'A';
        if ($score >= 14) return 'B';
        if ($score >= 12) return 'C';
        if ($score >= 10) return 'D';
        return 'E';
    }
}
