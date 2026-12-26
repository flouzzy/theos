<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\Course;
use App\Entity\Enum\CourseVisibilityEnum;
use App\Entity\Lesson;
use App\Entity\Module;
use App\Entity\Quiz;
use App\Entity\QuizOption;
use App\Entity\QuizQuestion;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Pedagogical curriculum write & publish MCP tool handlers for academie.lerocher.fr.
 * Supports creating, updating, and publishing/archiving courses, modules, lessons, and quizzes.
 * Zero direct deletion, zero student PII access.
 */
final class McpCurriculumToolHandler
{
    public const COURSE_STATUSES = ['draft', 'progress', 'published', 'private', 'archived'];
    public const MODULE_STATUSES = ['draft', 'published', 'private', 'archived'];
    public const LESSON_STATUSES = ['draft', 'published', 'private', 'archived'];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function createCourse(array $args): array
    {
        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'Le titre du cours est obligatoire.'];
        }

        $status = isset($args['status']) ? trim((string) $args['status']) : 'draft';
        if (!in_array($status, self::COURSE_STATUSES, true)) {
            return ['ok' => false, 'error' => 'Statut de cours invalide.'];
        }

        $author = $this->resolveDefaultAdminAuthor();
        if (!$author instanceof User) {
            return ['ok' => false, 'error' => 'Aucun compte administrateur disponible pour attribuer la paternité du cours.'];
        }

        $visibility = CourseVisibilityEnum::PUBLIC;
        if (isset($args['visibility']) && is_string($args['visibility'])) {
            $parsed = CourseVisibilityEnum::tryFrom(trim($args['visibility']));
            if ($parsed === null) {
                return ['ok' => false, 'error' => 'Visibilité invalide (public ou restricted).'];
            }
            $visibility = $parsed;
        }

        $course = new Course();
        $course->setTitle(mb_substr($title, 0, 255));
        $course->setDescription(isset($args['description']) ? (string) $args['description'] : null);
        $course->setStatus($status);
        $course->setVisibility($visibility);
        $course->setAuthor($author);
        if (isset($args['item_order'])) {
            $course->setItemOrder((int) $args['item_order']);
        }

        $this->em->persist($course);
        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $course->getId(),
                'title' => $course->getTitle(),
                'slug' => $course->getSlug(),
                'status' => $course->getStatus(),
                'visibility' => $course->getVisibility()->value,
                'item_order' => $course->getItemOrder(),
            ],
            'audit_diff' => ['action' => 'create_course', 'status' => $course->getStatus()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function updateCourse(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        $course = $id > 0 ? $this->em->getRepository(Course::class)->find($id) : null;
        if (!$course instanceof Course) {
            return ['ok' => false, 'error' => sprintf('Cours #%d introuvable.', $id)];
        }

        $beforeStatus = $course->getStatus();

        if (isset($args['title'])) {
            $title = trim((string) $args['title']);
            if ($title === '') {
                return ['ok' => false, 'error' => 'Le titre ne peut pas être vide.'];
            }
            $course->setTitle(mb_substr($title, 0, 255));
        }
        if (array_key_exists('description', $args)) {
            $course->setDescription($args['description'] !== null ? (string) $args['description'] : null);
        }
        if (isset($args['visibility'])) {
            $parsed = CourseVisibilityEnum::tryFrom(trim((string) $args['visibility']));
            if ($parsed === null) {
                return ['ok' => false, 'error' => 'Visibilité invalide (public ou restricted).'];
            }
            $course->setVisibility($parsed);
        }
        if (array_key_exists('item_order', $args)) {
            $course->setItemOrder($args['item_order'] !== null ? (int) $args['item_order'] : null);
        }
        if (isset($args['status'])) {
            $status = trim((string) $args['status']);
            if (!in_array($status, self::COURSE_STATUSES, true)) {
                return ['ok' => false, 'error' => 'Statut de cours invalide.'];
            }
            $course->setStatus($status);
        }

        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $course->getId(),
                'title' => $course->getTitle(),
                'slug' => $course->getSlug(),
                'status' => $course->getStatus(),
                'visibility' => $course->getVisibility()->value,
                'item_order' => $course->getItemOrder(),
            ],
            'audit_diff' => ['status_before' => $beforeStatus, 'status_after' => $course->getStatus()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function setCourseStatus(array $args): array
    {
        return $this->updateCourse([
            'id' => $args['id'] ?? 0,
            'status' => $args['status'] ?? '',
        ]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function createModule(array $args): array
    {
        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'Le titre du module est obligatoire.'];
        }

        $status = isset($args['status']) ? trim((string) $args['status']) : 'draft';
        if (!in_array($status, self::MODULE_STATUSES, true)) {
            return ['ok' => false, 'error' => 'Statut de module invalide.'];
        }

        $module = new Module();
        $module->setTitle(mb_substr($title, 0, 255));
        $module->setDescription(isset($args['description']) ? (string) $args['description'] : null);
        $module->setStatus($status);
        if (isset($args['item_order'])) {
            $module->setItemOrder((int) $args['item_order']);
        }

        $author = $this->resolveDefaultAdminAuthor();
        if ($author instanceof User) {
            $module->setAuthor($author);
        }

        if (isset($args['course_id']) && (int) $args['course_id'] > 0) {
            $course = $this->em->getRepository(Course::class)->find((int) $args['course_id']);
            if (!$course instanceof Course) {
                return ['ok' => false, 'error' => sprintf('Cours #%d introuvable.', (int) $args['course_id'])];
            }
            $module->addCourse($course);
        }

        $this->em->persist($module);
        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $module->getId(),
                'title' => $module->getTitle(),
                'slug' => $module->getSlug(),
                'status' => $module->getStatus(),
                'item_order' => $module->getItemOrder(),
                'course_ids' => array_values(array_map(static fn (Course $c): ?int => $c->getId(), $module->getCourses()->toArray())),
            ],
            'audit_diff' => ['action' => 'create_module', 'status' => $module->getStatus()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function updateModule(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        $module = $id > 0 ? $this->em->getRepository(Module::class)->find($id) : null;
        if (!$module instanceof Module) {
            return ['ok' => false, 'error' => sprintf('Module #%d introuvable.', $id)];
        }

        $beforeStatus = $module->getStatus();

        if (isset($args['title'])) {
            $title = trim((string) $args['title']);
            if ($title === '') {
                return ['ok' => false, 'error' => 'Le titre ne peut pas être vide.'];
            }
            $module->setTitle(mb_substr($title, 0, 255));
        }
        if (array_key_exists('description', $args)) {
            $module->setDescription($args['description'] !== null ? (string) $args['description'] : null);
        }
        if (array_key_exists('item_order', $args)) {
            $module->setItemOrder($args['item_order'] !== null ? (int) $args['item_order'] : null);
        }
        if (isset($args['status'])) {
            $status = trim((string) $args['status']);
            if (!in_array($status, self::MODULE_STATUSES, true)) {
                return ['ok' => false, 'error' => 'Statut de module invalide.'];
            }
            $module->setStatus($status);
        }
        if (isset($args['course_id']) && (int) $args['course_id'] > 0) {
            $course = $this->em->getRepository(Course::class)->find((int) $args['course_id']);
            if (!$course instanceof Course) {
                return ['ok' => false, 'error' => sprintf('Cours #%d introuvable.', (int) $args['course_id'])];
            }
            $module->addCourse($course);
        }

        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $module->getId(),
                'title' => $module->getTitle(),
                'slug' => $module->getSlug(),
                'status' => $module->getStatus(),
                'item_order' => $module->getItemOrder(),
                'course_ids' => array_values(array_map(static fn (Course $c): ?int => $c->getId(), $module->getCourses()->toArray())),
            ],
            'audit_diff' => ['status_before' => $beforeStatus, 'status_after' => $module->getStatus()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function setModuleStatus(array $args): array
    {
        return $this->updateModule([
            'id' => $args['id'] ?? 0,
            'status' => $args['status'] ?? '',
        ]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function createLesson(array $args): array
    {
        $moduleId = (int) ($args['module_id'] ?? 0);
        $module = $moduleId > 0 ? $this->em->getRepository(Module::class)->find($moduleId) : null;
        if (!$module instanceof Module) {
            return ['ok' => false, 'error' => sprintf('Module #%d introuvable.', $moduleId)];
        }

        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'Le titre de la leçon est obligatoire.'];
        }

        $status = isset($args['status']) ? trim((string) $args['status']) : 'draft';
        if (!in_array($status, self::LESSON_STATUSES, true)) {
            return ['ok' => false, 'error' => 'Statut de leçon invalide.'];
        }

        $lesson = new Lesson();
        $lesson->setModule($module);
        $lesson->setTitle(mb_substr($title, 0, 255));
        $lesson->setStatus($status);
        if (isset($args['description'])) {
            $lesson->setDescription((string) $args['description']);
        }
        if (isset($args['content'])) {
            $lesson->setContent((string) $args['content']);
        }
        if (isset($args['video_url'])) {
            $lesson->setVideoUrl(mb_substr(trim((string) $args['video_url']), 0, 255) ?: null);
        }
        if (isset($args['duration'])) {
            $lesson->setDuration(max(0, (int) $args['duration']));
        }
        if (isset($args['item_order'])) {
            $lesson->setItemOrder((int) $args['item_order']);
        }
        if (isset($args['transcript'])) {
            $lesson->setTranscript((string) $args['transcript']);
        }

        $author = $this->resolveDefaultAdminAuthor();
        if ($author instanceof User) {
            $lesson->setAuthor($author);
        }

        $this->em->persist($lesson);
        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $lesson->getId(),
                'module_id' => $module->getId(),
                'title' => $lesson->getTitle(),
                'slug' => $lesson->getSlug(),
                'status' => $lesson->getStatus(),
                'item_order' => $lesson->getItemOrder(),
            ],
            'audit_diff' => ['action' => 'create_lesson', 'module_id' => $module->getId(), 'status' => $lesson->getStatus()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function updateLesson(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        $lesson = $id > 0 ? $this->em->getRepository(Lesson::class)->find($id) : null;
        if (!$lesson instanceof Lesson) {
            return ['ok' => false, 'error' => sprintf('Leçon #%d introuvable.', $id)];
        }

        $beforeStatus = $lesson->getStatus();

        if (isset($args['title'])) {
            $title = trim((string) $args['title']);
            if ($title === '') {
                return ['ok' => false, 'error' => 'Le titre ne peut pas être vide.'];
            }
            $lesson->setTitle(mb_substr($title, 0, 255));
        }
        if (array_key_exists('description', $args)) {
            $lesson->setDescription($args['description'] !== null ? (string) $args['description'] : null);
        }
        if (array_key_exists('content', $args)) {
            $lesson->setContent($args['content'] !== null ? (string) $args['content'] : null);
        }
        if (array_key_exists('video_url', $args)) {
            $val = $args['video_url'] !== null ? trim((string) $args['video_url']) : '';
            $lesson->setVideoUrl($val !== '' ? mb_substr($val, 0, 255) : null);
        }
        if (array_key_exists('duration', $args)) {
            $lesson->setDuration($args['duration'] !== null ? max(0, (int) $args['duration']) : null);
        }
        if (array_key_exists('item_order', $args)) {
            $lesson->setItemOrder($args['item_order'] !== null ? (int) $args['item_order'] : null);
        }
        if (array_key_exists('transcript', $args)) {
            $lesson->setTranscript($args['transcript'] !== null ? (string) $args['transcript'] : null);
        }
        if (isset($args['status'])) {
            $status = trim((string) $args['status']);
            if (!in_array($status, self::LESSON_STATUSES, true)) {
                return ['ok' => false, 'error' => 'Statut de leçon invalide.'];
            }
            $lesson->setStatus($status);
        }

        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $lesson->getId(),
                'module_id' => $lesson->getModule()?->getId(),
                'title' => $lesson->getTitle(),
                'slug' => $lesson->getSlug(),
                'status' => $lesson->getStatus(),
                'item_order' => $lesson->getItemOrder(),
            ],
            'audit_diff' => ['status_before' => $beforeStatus, 'status_after' => $lesson->getStatus()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function setLessonStatus(array $args): array
    {
        return $this->updateLesson([
            'id' => $args['id'] ?? 0,
            'status' => $args['status'] ?? '',
        ]);
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function createQuiz(array $args): array
    {
        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'Le titre du quiz est obligatoire.'];
        }

        $lesson = null;
        $module = null;
        if (isset($args['lesson_id']) && (int) $args['lesson_id'] > 0) {
            $lesson = $this->em->getRepository(Lesson::class)->find((int) $args['lesson_id']);
            if (!$lesson instanceof Lesson) {
                return ['ok' => false, 'error' => sprintf('Leçon #%d introuvable.', (int) $args['lesson_id'])];
            }
        }
        if (isset($args['module_id']) && (int) $args['module_id'] > 0) {
            $module = $this->em->getRepository(Module::class)->find((int) $args['module_id']);
            if (!$module instanceof Module) {
                return ['ok' => false, 'error' => sprintf('Module #%d introuvable.', (int) $args['module_id'])];
            }
        }
        if ($lesson === null && $module === null) {
            return ['ok' => false, 'error' => 'Un quiz doit être rattaché à un lesson_id ou un module_id.'];
        }

        $quiz = new Quiz();
        $quiz->setTitle(mb_substr($title, 0, 255));
        $quiz->setDescription(isset($args['description']) ? (string) $args['description'] : null);
        $quiz->setType(isset($args['type']) ? trim((string) $args['type']) : Quiz::TYPE_QUIZ);
        $quiz->setStatus(isset($args['status']) ? trim((string) $args['status']) : Quiz::STATUS_PUBLISHED);
        $quiz->setLesson($lesson);
        $quiz->setModule($module);

        if (isset($args['course_id']) && (int) $args['course_id'] > 0) {
            $course = $this->em->getRepository(Course::class)->find((int) $args['course_id']);
            if ($course instanceof Course) {
                $quiz->setCourse($course);
            }
        }
        if (isset($args['passing_score_percent'])) {
            $quiz->setPassingScorePercent((int) $args['passing_score_percent']);
        }
        if (isset($args['max_attempts'])) {
            $quiz->setMaxAttempts((int) $args['max_attempts']);
        }
        if (array_key_exists('publish_evaluation', $args)) {
            $quiz->setPublishEvaluation((bool) $args['publish_evaluation']);
        }
        if (isset($args['evaluation_max_score'])) {
            $quiz->setEvaluationMaxScore((float) $args['evaluation_max_score']);
        }

        $questionsInput = $args['questions'] ?? [];
        if (is_array($questionsInput)) {
            $err = $this->populateQuizQuestions($quiz, $questionsInput);
            if ($err !== null) {
                return ['ok' => false, 'error' => $err];
            }
        }

        $this->em->persist($quiz);
        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $quiz->getId(),
                'title' => $quiz->getTitle(),
                'lesson_id' => $quiz->getLesson()?->getId(),
                'module_id' => $quiz->getModule()?->getId(),
                'questions_count' => $quiz->getQuestions()->count(),
            ],
            'audit_diff' => ['action' => 'create_quiz', 'questions_count' => $quiz->getQuestions()->count()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function updateQuiz(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        $quiz = $id > 0 ? $this->em->getRepository(Quiz::class)->find($id) : null;
        if (!$quiz instanceof Quiz) {
            return ['ok' => false, 'error' => sprintf('Quiz #%d introuvable.', $id)];
        }

        if (isset($args['title'])) {
            $title = trim((string) $args['title']);
            if ($title === '') {
                return ['ok' => false, 'error' => 'Le titre du quiz ne peut pas être vide.'];
            }
            $quiz->setTitle(mb_substr($title, 0, 255));
        }

        if (isset($args['questions']) && is_array($args['questions'])) {
            foreach ($quiz->getQuestions()->toArray() as $existingQuestion) {
                $quiz->removeQuestion($existingQuestion);
            }
            $err = $this->populateQuizQuestions($quiz, $args['questions']);
            if ($err !== null) {
                return ['ok' => false, 'error' => $err];
            }
        }

        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $quiz->getId(),
                'title' => $quiz->getTitle(),
                'lesson_id' => $quiz->getLesson()?->getId(),
                'module_id' => $quiz->getModule()?->getId(),
                'questions_count' => $quiz->getQuestions()->count(),
            ],
            'audit_diff' => ['action' => 'update_quiz', 'questions_count' => $quiz->getQuestions()->count()],
        ];
    }

    /** @param array<int|string, mixed> $questionsInput */
    private function populateQuizQuestions(Quiz $quiz, array $questionsInput): ?string
    {
        foreach ($questionsInput as $index => $qData) {
            if (!is_array($qData)) {
                return sprintf('Question #%d invalide.', (int) $index + 1);
            }
            $qText = trim((string) ($qData['text'] ?? ''));
            if ($qText === '') {
                return sprintf('Le texte de la question #%d est obligatoire.', (int) $index + 1);
            }
            $question = new QuizQuestion();
            $question->setText($qText);
            $qType = isset($qData['type']) ? trim((string) $qData['type']) : QuizQuestion::TYPE_SINGLE_CHOICE;
            $question->setType($qType);
            $question->setPoints(isset($qData['points']) ? (float) $qData['points'] : 1.0);
            $question->setPosition((int) $index);
            if (isset($qData['explanation'])) {
                $question->setExplanation(trim((string) $qData['explanation']) ?: null);
            }
            if (isset($qData['grading_rubric'])) {
                $question->setGradingRubric(trim((string) $qData['grading_rubric']) ?: null);
            }

            if ($question->isAutoGraded()) {
                $options = $qData['options'] ?? [];
                if (!is_array($options) || count($options) < 2) {
                    return sprintf('La question #%d doit contenir au moins 2 options.', (int) $index + 1);
                }

                $hasCorrect = false;
                foreach ($options as $oData) {
                    if (!is_array($oData) || trim((string) ($oData['text'] ?? '')) === '') {
                        return sprintf('Option invalide dans la question #%d.', (int) $index + 1);
                    }
                    $option = new QuizOption();
                    $option->setText(trim((string) $oData['text']));
                    $isCorrect = (bool) ($oData['is_correct'] ?? false);
                    $option->setIsCorrect($isCorrect);
                    if ($isCorrect) {
                        $hasCorrect = true;
                    }
                    $question->addOption($option);
                }

                if (!$hasCorrect) {
                    return sprintf('La question #%d doit avoir au moins une bonne réponse (is_correct: true).', (int) $index + 1);
                }
            }

            $quiz->addQuestion($question);
        }

        return null;
    }

    private function resolveDefaultAdminAuthor(): ?User
    {
        /** @var list<User> $admins */
        $admins = $this->em->getRepository(User::class)->createQueryBuilder('u')
            ->where('u.roles LIKE :superAdmin OR u.roles LIKE :admin')
            ->setParameter('superAdmin', '%ROLE_SUPER_ADMIN%')
            ->setParameter('admin', '%ROLE_ADMIN%')
            ->orderBy('u.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $admins[0] ?? null;
    }
}
