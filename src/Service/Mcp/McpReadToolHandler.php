<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\Calendar;
use App\Entity\Cohort;
use App\Entity\Completion;
use App\Entity\Course;
use App\Entity\CourseCompletion;
use App\Entity\Event;
use App\Entity\EventCategory;
use App\Entity\Lesson;
use App\Entity\Module;
use App\Entity\Page;
use App\Entity\Quiz;
use App\Entity\QuizAttempt;
use App\Entity\QuizOption;
use App\Entity\QuizQuestion;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Read-only and anonymized analytics MCP tool handlers for academie.lerocher.fr.
 * Strictly zero student PII (no names, emails, phones, notes, messages, or personal evaluations).
 */
final class McpReadToolHandler
{
    private const BASE_URL = 'https://academie.lerocher.fr';

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function getAcademyOverview(): array
    {
        $coursesByStatus = $this->countByStatus(Course::class);
        $modulesByStatus = $this->countByStatus(Module::class);
        $lessonsByStatus = $this->countByStatus(Lesson::class);
        $cohortsByStatus = $this->countByStatus(Cohort::class);

        $now = new \DateTimeImmutable();
        $upcomingEventsCount = (int) $this->em->getRepository(Event::class)->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where('e.startAt >= :now')
            ->setParameter('now', $now)
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'ok' => true,
            'data' => [
                'courses' => [
                    'total' => array_sum($coursesByStatus),
                    'by_status' => $coursesByStatus,
                ],
                'modules' => [
                    'total' => array_sum($modulesByStatus),
                    'by_status' => $modulesByStatus,
                ],
                'lessons' => [
                    'total' => array_sum($lessonsByStatus),
                    'by_status' => $lessonsByStatus,
                ],
                'quizzes_total' => (int) $this->em->getRepository(Quiz::class)->count([]),
                'cohorts' => [
                    'total' => array_sum($cohortsByStatus),
                    'by_status' => $cohortsByStatus,
                ],
                'pages_total' => (int) $this->em->getRepository(Page::class)->count([]),
                'calendars_total' => (int) $this->em->getRepository(Calendar::class)->count([]),
                'upcoming_events_count' => $upcomingEventsCount,
                'anonymized_activity' => [
                    'lesson_completions_total' => (int) $this->em->getRepository(Completion::class)->count([]),
                    'course_completions_total' => (int) $this->em->getRepository(CourseCompletion::class)->count([]),
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function listCourses(array $args): array
    {
        $limit = $this->clampLimit($args['limit'] ?? 30, 1, 100);
        $qb = $this->em->getRepository(Course::class)->createQueryBuilder('c')
            ->orderBy('c.itemOrder', 'ASC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults($limit);

        if (isset($args['status']) && is_string($args['status']) && trim($args['status']) !== '') {
            $qb->andWhere('c.status = :status')->setParameter('status', trim($args['status']));
        }
        if (isset($args['visibility']) && is_string($args['visibility']) && trim($args['visibility']) !== '') {
            $qb->andWhere('c.visibility = :visibility')->setParameter('visibility', trim($args['visibility']));
        }

        /** @var list<Course> $courses */
        $courses = $qb->getQuery()->getResult();

        return [
            'ok' => true,
            'data' => [
                'count' => count($courses),
                'courses' => array_map(fn (Course $c): array => $this->formatCourseSummary($c), $courses),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function getCourse(array $args): array
    {
        $course = $this->findCourse($args);
        if (!$course instanceof Course) {
            return ['ok' => false, 'error' => 'Cours introuvable (fournissez un id ou un slug valide).'];
        }

        $modules = [];
        foreach ($course->getModules() as $module) {
            $lessons = [];
            foreach ($module->getLessons() as $lesson) {
                $lessons[] = [
                    'id' => $lesson->getId(),
                    'title' => $lesson->getTitle(),
                    'slug' => $lesson->getSlug(),
                    'status' => $lesson->getStatus(),
                    'item_order' => $lesson->getItemOrder(),
                    'duration' => $lesson->getDuration(),
                    'has_video' => ($lesson->getVideoUrl() !== null && $lesson->getVideoUrl() !== '') || ($lesson->getVideoEmbeded() !== null && $lesson->getVideoEmbeded() !== ''),
                    'quizzes_count' => $lesson->getQuizzes()->count(),
                ];
            }

            $modules[] = [
                'id' => $module->getId(),
                'title' => $module->getTitle(),
                'slug' => $module->getSlug(),
                'status' => $module->getStatus(),
                'item_order' => $module->getItemOrder(),
                'lessons_count' => count($lessons),
                'lessons' => $lessons,
                'quizzes_count' => $module->getQuizzes()->count(),
            ];
        }

        $data = $this->formatCourseSummary($course);
        $data['description'] = $course->getDescription();
        $data['modules'] = $modules;
        $data['cohorts'] = array_values(array_map(static fn (Cohort $cohort): array => [
            'id' => $cohort->getId(),
            'title' => $cohort->getTitle(),
            'year' => $cohort->getYear(),
            'status' => $cohort->getStatus(),
        ], $course->getCohorts()->toArray()));

        return ['ok' => true, 'data' => $data];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function listModules(array $args): array
    {
        $limit = $this->clampLimit($args['limit'] ?? 40, 1, 100);
        $qb = $this->em->getRepository(Module::class)->createQueryBuilder('m')
            ->orderBy('m.itemOrder', 'ASC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limit);

        if (isset($args['status']) && is_string($args['status']) && trim($args['status']) !== '') {
            $qb->andWhere('m.status = :status')->setParameter('status', trim($args['status']));
        }
        if (isset($args['course_id']) && (int) $args['course_id'] > 0) {
            $qb->innerJoin('m.courses', 'c')
                ->andWhere('c.id = :courseId')
                ->setParameter('courseId', (int) $args['course_id']);
        }

        /** @var list<Module> $modules */
        $modules = $qb->getQuery()->getResult();

        return [
            'ok' => true,
            'data' => [
                'count' => count($modules),
                'modules' => array_map(static fn (Module $m): array => [
                    'id' => $m->getId(),
                    'title' => $m->getTitle(),
                    'slug' => $m->getSlug(),
                    'status' => $m->getStatus(),
                    'item_order' => $m->getItemOrder(),
                    'course_ids' => array_values(array_map(static fn (Course $c): ?int => $c->getId(), $m->getCourses()->toArray())),
                    'lessons_count' => $m->getLessons()->count(),
                    'quizzes_count' => $m->getQuizzes()->count(),
                ], $modules),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function getModule(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            return ['ok' => false, 'error' => 'id invalide (entier >= 1 requis).'];
        }

        $module = $this->em->getRepository(Module::class)->find($id);
        if (!$module instanceof Module) {
            return ['ok' => false, 'error' => sprintf('Module #%d introuvable.', $id)];
        }

        return [
            'ok' => true,
            'data' => [
                'id' => $module->getId(),
                'title' => $module->getTitle(),
                'slug' => $module->getSlug(),
                'description' => $module->getDescription(),
                'status' => $module->getStatus(),
                'item_order' => $module->getItemOrder(),
                'course_ids' => array_values(array_map(static fn (Course $c): ?int => $c->getId(), $module->getCourses()->toArray())),
                'lessons' => array_values(array_map(static fn (Lesson $l): array => [
                    'id' => $l->getId(),
                    'title' => $l->getTitle(),
                    'slug' => $l->getSlug(),
                    'status' => $l->getStatus(),
                    'item_order' => $l->getItemOrder(),
                    'duration' => $l->getDuration(),
                ], $module->getLessons()->toArray())),
                'quizzes' => array_values(array_map(fn (Quiz $q): array => $this->formatQuiz($q), $module->getQuizzes()->toArray())),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function listLessons(array $args): array
    {
        $limit = $this->clampLimit($args['limit'] ?? 40, 1, 100);
        $qb = $this->em->getRepository(Lesson::class)->createQueryBuilder('l')
            ->orderBy('l.itemOrder', 'ASC')
            ->addOrderBy('l.id', 'DESC')
            ->setMaxResults($limit);

        if (isset($args['module_id']) && (int) $args['module_id'] > 0) {
            $qb->andWhere('l.module = :moduleId')->setParameter('moduleId', (int) $args['module_id']);
        }
        if (isset($args['status']) && is_string($args['status']) && trim($args['status']) !== '') {
            $qb->andWhere('l.status = :status')->setParameter('status', trim($args['status']));
        }

        /** @var list<Lesson> $lessons */
        $lessons = $qb->getQuery()->getResult();

        return [
            'ok' => true,
            'data' => [
                'count' => count($lessons),
                'lessons' => array_map(static fn (Lesson $l): array => [
                    'id' => $l->getId(),
                    'module_id' => $l->getModule()?->getId(),
                    'title' => $l->getTitle(),
                    'slug' => $l->getSlug(),
                    'status' => $l->getStatus(),
                    'item_order' => $l->getItemOrder(),
                    'duration' => $l->getDuration(),
                    'video_url' => $l->getVideoUrl(),
                    'quizzes_count' => $l->getQuizzes()->count(),
                ], $lessons),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function getLesson(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            return ['ok' => false, 'error' => 'id invalide (entier >= 1 requis).'];
        }

        $lesson = $this->em->getRepository(Lesson::class)->find($id);
        if (!$lesson instanceof Lesson) {
            return ['ok' => false, 'error' => sprintf('Leçon #%d introuvable.', $id)];
        }

        return [
            'ok' => true,
            'data' => [
                'id' => $lesson->getId(),
                'module_id' => $lesson->getModule()?->getId(),
                'module_title' => $lesson->getModule()?->getTitle(),
                'title' => $lesson->getTitle(),
                'slug' => $lesson->getSlug(),
                'status' => $lesson->getStatus(),
                'item_order' => $lesson->getItemOrder(),
                'description' => $lesson->getDescription(),
                'content' => $lesson->getContent(),
                'video_url' => $lesson->getVideoUrl(),
                'video_embeded' => $lesson->getVideoEmbeded(),
                'duration' => $lesson->getDuration(),
                'transcript' => $lesson->getTranscript(),
                'completions_count' => $lesson->getCompletions()->count(),
                'quizzes' => array_values(array_map(fn (Quiz $q): array => $this->formatQuiz($q), $lesson->getQuizzes()->toArray())),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function listCohorts(array $args): array
    {
        $limit = $this->clampLimit($args['limit'] ?? 30, 1, 100);
        $qb = $this->em->getRepository(Cohort::class)->createQueryBuilder('c')
            ->orderBy('c.year', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults($limit);

        if (isset($args['status']) && is_string($args['status']) && trim($args['status']) !== '') {
            $qb->andWhere('c.status = :status')->setParameter('status', trim($args['status']));
        }
        if (isset($args['year']) && (int) $args['year'] > 0) {
            $qb->andWhere('c.year = :year')->setParameter('year', (int) $args['year']);
        }

        /** @var list<Cohort> $cohorts */
        $cohorts = $qb->getQuery()->getResult();

        return [
            'ok' => true,
            'data' => [
                'count' => count($cohorts),
                'cohorts' => array_map(fn (Cohort $c): array => $this->formatCohortSummary($c), $cohorts),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function getCohort(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        if ($id <= 0) {
            return ['ok' => false, 'error' => 'id invalide (entier >= 1 requis).'];
        }

        $cohort = $this->em->getRepository(Cohort::class)->find($id);
        if (!$cohort instanceof Cohort) {
            return ['ok' => false, 'error' => sprintf('Cohorte #%d introuvable.', $id)];
        }

        $data = $this->formatCohortSummary($cohort);
        $data['description'] = $cohort->getDescription();
        $data['calendar_id'] = $cohort->getCalendar()?->getId();
        $data['calendar_title'] = $cohort->getCalendar()?->getTitle();
        $data['courses'] = array_values(array_map(static fn (Course $course): array => [
            'id' => $course->getId(),
            'title' => $course->getTitle(),
            'status' => $course->getStatus(),
        ], $cohort->getCourses()->toArray()));

        return ['ok' => true, 'data' => $data];
    }

    /**
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function listCalendars(): array
    {
        /** @var list<Calendar> $calendars */
        $calendars = $this->em->getRepository(Calendar::class)->findBy([], ['id' => 'DESC']);
        /** @var list<EventCategory> $categories */
        $categories = $this->em->getRepository(EventCategory::class)->findBy([], ['name' => 'ASC']);

        return [
            'ok' => true,
            'data' => [
                'calendars' => array_map(static fn (Calendar $cal): array => [
                    'id' => $cal->getId(),
                    'title' => $cal->getTitle(),
                    'description' => $cal->getDescription(),
                    'events_count' => $cal->getEvents()->count(),
                    'cohorts_count' => $cal->getCohorts()->count(),
                ], $calendars),
                'event_categories' => array_map(static fn (EventCategory $cat): array => [
                    'id' => $cat->getId(),
                    'name' => $cat->getName(),
                ], $categories),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function listEvents(array $args): array
    {
        $limit = $this->clampLimit($args['limit'] ?? 40, 1, 100);
        $qb = $this->em->getRepository(Event::class)->createQueryBuilder('e')
            ->orderBy('e.startAt', 'ASC')
            ->setMaxResults($limit);

        if (isset($args['calendar_id']) && (int) $args['calendar_id'] > 0) {
            $qb->andWhere('e.calendar = :calendarId')->setParameter('calendarId', (int) $args['calendar_id']);
        }
        if (isset($args['cohort_id']) && (int) $args['cohort_id'] > 0) {
            $qb->andWhere('e.cohort = :cohortId')->setParameter('cohortId', (int) $args['cohort_id']);
        }
        if (isset($args['from']) && is_string($args['from']) && trim($args['from']) !== '') {
            try {
                $from = new \DateTimeImmutable(trim($args['from']));
                $qb->andWhere('e.startAt >= :from')->setParameter('from', $from);
            } catch (\Throwable) {
                return ['ok' => false, 'error' => 'Date "from" invalide (format ISO 8601 attendu).'];
            }
        }
        if (isset($args['to']) && is_string($args['to']) && trim($args['to']) !== '') {
            try {
                $to = new \DateTimeImmutable(trim($args['to']));
                $qb->andWhere('e.startAt <= :to')->setParameter('to', $to);
            } catch (\Throwable) {
                return ['ok' => false, 'error' => 'Date "to" invalide (format ISO 8601 attendu).'];
            }
        }

        /** @var list<Event> $events */
        $events = $qb->getQuery()->getResult();

        return [
            'ok' => true,
            'data' => [
                'count' => count($events),
                'events' => array_map(static fn (Event $e): array => [
                    'id' => $e->getId(),
                    'title' => $e->getTitle(),
                    'start_at' => $e->getStartAt()?->format(\DateTimeInterface::ATOM),
                    'end_at' => $e->getEndAt()?->format(\DateTimeInterface::ATOM),
                    'location' => $e->getLocation(),
                    'calendar_id' => $e->getCalendar()?->getId(),
                    'cohort_id' => $e->getCohort()?->getId(),
                    'category_id' => $e->getType()?->getId(),
                    'category_name' => $e->getType()?->getName(),
                ], $events),
            ],
        ];
    }

    /**
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function listPages(): array
    {
        /** @var list<Page> $pages */
        $pages = $this->em->getRepository(Page::class)->findBy([], ['id' => 'ASC']);

        return [
            'ok' => true,
            'data' => [
                'count' => count($pages),
                'pages' => array_map(static fn (Page $p): array => [
                    'id' => $p->getId(),
                    'title' => $p->getTitle(),
                    'slug' => $p->getSlug(),
                    'updated_at' => $p->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
                ], $pages),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function getPage(array $args): array
    {
        $repo = $this->em->getRepository(Page::class);
        $page = null;
        if (isset($args['id']) && (int) $args['id'] > 0) {
            $page = $repo->find((int) $args['id']);
        } elseif (isset($args['slug']) && is_string($args['slug']) && trim($args['slug']) !== '') {
            $page = $repo->findOneBy(['slug' => trim($args['slug'])]);
        }

        if (!$page instanceof Page) {
            return ['ok' => false, 'error' => 'Page introuvable (fournissez un id ou un slug valide).'];
        }

        return [
            'ok' => true,
            'data' => [
                'id' => $page->getId(),
                'title' => $page->getTitle(),
                'slug' => $page->getSlug(),
                'content' => $page->getContent(),
                'updated_at' => $page->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data: array<string, mixed>}
     */
    public function listQuizzes(array $args): array
    {
        $limit = $this->clampLimit($args['limit'] ?? 40, 1, 100);
        $qb = $this->em->getRepository(Quiz::class)->createQueryBuilder('q')
            ->orderBy('q.id', 'DESC')
            ->setMaxResults($limit);

        if (isset($args['type']) && is_string($args['type']) && trim($args['type']) !== '') {
            $qb->andWhere('q.type = :type')->setParameter('type', trim($args['type']));
        }
        if (isset($args['status']) && is_string($args['status']) && trim($args['status']) !== '') {
            $qb->andWhere('q.status = :status')->setParameter('status', trim($args['status']));
        }

        /** @var list<Quiz> $quizzes */
        $quizzes = $qb->getQuery()->getResult();

        return [
            'ok' => true,
            'data' => [
                'count' => count($quizzes),
                'quizzes' => array_map(static fn (Quiz $q): array => [
                    'id' => $q->getId(),
                    'title' => $q->getTitle(),
                    'type' => $q->getType(),
                    'status' => $q->getStatus(),
                    'lesson_id' => $q->getLesson()?->getId(),
                    'module_id' => $q->getModule()?->getId(),
                    'course_id' => $q->getCourse()?->getId(),
                    'cohort_id' => $q->getCohort()?->getId(),
                    'questions_count' => $q->getQuestions()->count(),
                    'total_points' => $q->getTotalPoints(),
                    'publish_evaluation' => $q->isPublishEvaluation(),
                    'due_at' => $q->getDueAt()?->format(\DateTimeInterface::ATOM),
                ], $quizzes),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function getQuizStats(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        $quiz = $id > 0 ? $this->em->getRepository(Quiz::class)->find($id) : null;
        if (!$quiz instanceof Quiz) {
            return ['ok' => false, 'error' => sprintf('Quiz #%d introuvable.', $id)];
        }

        /** @var list<QuizAttempt> $attempts */
        $attempts = $this->em->getRepository(QuizAttempt::class)->createQueryBuilder('a')
            ->where('a.quiz = :quiz')
            ->andWhere('a.status != :inProgress')
            ->setParameter('quiz', $quiz)
            ->setParameter('inProgress', QuizAttempt::STATUS_IN_PROGRESS)
            ->getQuery()
            ->getResult();

        $pending = 0;
        $graded = 0;
        $passed = 0;
        $pctSum = 0;

        foreach ($attempts as $a) {
            if ($a->getStatus() === QuizAttempt::STATUS_PENDING_REVIEW) {
                $pending++;
            } elseif ($a->getStatus() === QuizAttempt::STATUS_GRADED) {
                $graded++;
                $pctSum += $a->getPercentage();
                if ($a->isPassed()) {
                    $passed++;
                }
            }
        }

        return [
            'ok' => true,
            'data' => [
                'quiz_id' => $quiz->getId(),
                'title' => $quiz->getTitle(),
                'type' => $quiz->getType(),
                'submitted_total' => count($attempts),
                'pending_review_count' => $pending,
                'graded_count' => $graded,
                'average_percentage' => $graded > 0 ? (int) round($pctSum / $graded) : null,
                'pass_rate_percentage' => $graded > 0 ? (int) round(($passed / $graded) * 100) : null,
            ],
        ];
    }

    /** @return array<string, int> */
    private function countByStatus(string $entityClass): array
    {
        $rows = $this->em->getRepository($entityClass)->createQueryBuilder('x')
            ->select('COALESCE(x.status, \'draft\') AS status, COUNT(x.id) AS total')
            ->groupBy('x.status')
            ->getQuery()
            ->getArrayResult();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['status']] = (int) $row['total'];
        }

        return $out;
    }

    /** @param array<string, mixed> $args */
    private function findCourse(array $args): ?Course
    {
        $repo = $this->em->getRepository(Course::class);
        if (isset($args['id']) && (int) $args['id'] > 0) {
            $found = $repo->find((int) $args['id']);

            return $found instanceof Course ? $found : null;
        }
        if (isset($args['slug']) && is_string($args['slug']) && trim($args['slug']) !== '') {
            $found = $repo->findOneBy(['slug' => trim($args['slug'])]);

            return $found instanceof Course ? $found : null;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function formatCourseSummary(Course $course): array
    {
        $image = $course->getImage();

        return [
            'id' => $course->getId(),
            'title' => $course->getTitle(),
            'slug' => $course->getSlug(),
            'status' => $course->getStatus(),
            'visibility' => $course->getVisibility()->value,
            'item_order' => $course->getItemOrder(),
            'image_url' => $image !== null && $image !== '' ? self::BASE_URL . '/' . ltrim($image, '/') : null,
            'modules_count' => $course->getModules()->count(),
            'enrolled_students_count' => $course->getUsers()->count(),
            'completions_count' => $course->getCompletions()->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function formatCohortSummary(Cohort $cohort): array
    {
        $image = $cohort->getImage();

        return [
            'id' => $cohort->getId(),
            'title' => $cohort->getTitle(),
            'slug' => $cohort->getSlug(),
            'year' => $cohort->getYear(),
            'status' => $cohort->getStatus(),
            'start_at' => $cohort->getStartAt()?->format('Y-m-d'),
            'image_url' => $image !== null && $image !== '' ? self::BASE_URL . '/' . ltrim($image, '/') : null,
            'courses_count' => $cohort->getCourses()->count(),
            'students_count' => $cohort->getUsers()->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function formatQuiz(Quiz $quiz): array
    {
        return [
            'id' => $quiz->getId(),
            'title' => $quiz->getTitle(),
            'questions' => array_values(array_map(static fn (QuizQuestion $q): array => [
                'id' => $q->getId(),
                'text' => $q->getText(),
                'options' => array_values(array_map(static fn (QuizOption $o): array => [
                    'id' => $o->getId(),
                    'text' => $o->getText(),
                    'is_correct' => (bool) $o->isCorrect(),
                ], $q->getOptions()->toArray())),
            ], $quiz->getQuestions()->toArray())),
        ];
    }

    private function clampLimit(mixed $raw, int $min, int $max): int
    {
        $val = (int) $raw;

        return max($min, min($max, $val > 0 ? $val : $min));
    }
}
