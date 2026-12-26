<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Cohort;
use App\Entity\Course;
use App\Entity\Lesson;
use App\Entity\Module;
use App\Entity\Quiz;
use App\Entity\QuizOption;
use App\Entity\QuizQuestion;
use App\Repository\CohortRepository;
use App\Repository\CourseRepository;
use App\Repository\LessonRepository;
use App\Repository\ModuleRepository;
use App\Repository\QuizRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/quizzes', name: 'admin_quiz_')]
final class QuizAdminController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly QuizRepository $quizRepository,
        private readonly CourseRepository $courseRepository,
        private readonly ModuleRepository $moduleRepository,
        private readonly LessonRepository $lessonRepository,
        private readonly CohortRepository $cohortRepository,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/quiz/index.html.twig', [
            'quizzes' => $this->quizRepository->findBy([], ['id' => 'DESC']),
        ]);
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $quiz = new Quiz();
        $quiz->setStatus(Quiz::STATUS_DRAFT);

        if ($request->isMethod('POST')) {
            return $this->handleSave($quiz, $request, true);
        }

        return $this->renderForm($quiz);
    }

    #[Route('/{id}/edit', name: 'edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Quiz $quiz, Request $request): Response
    {
        if ($request->isMethod('POST')) {
            return $this->handleSave($quiz, $request, false);
        }

        return $this->renderForm($quiz);
    }

    private function renderForm(Quiz $quiz): Response
    {
        $questionsData = [];
        foreach ($quiz->getQuestions() as $q) {
            $opts = [];
            foreach ($q->getOptions() as $o) {
                $opts[] = [
                    'text' => (string) $o->getText(),
                    'is_correct' => (bool) $o->isCorrect(),
                ];
            }
            $questionsData[] = [
                'text' => (string) $q->getText(),
                'type' => $q->getType(),
                'points' => $q->getPoints(),
                'explanation' => (string) ($q->getExplanation() ?? ''),
                'grading_rubric' => (string) ($q->getGradingRubric() ?? ''),
                'is_required' => $q->isRequired(),
                'options' => $opts,
            ];
        }

        return $this->render('admin/quiz/form.html.twig', [
            'quiz' => $quiz,
            'questions_json' => json_encode($questionsData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]',
            'courses' => $this->courseRepository->findBy([], ['title' => 'ASC']),
            'modules' => $this->moduleRepository->findBy([], ['title' => 'ASC']),
            'lessons' => $this->lessonRepository->findBy([], ['title' => 'ASC']),
            'cohorts' => $this->cohortRepository->findBy([], ['year' => 'DESC', 'title' => 'ASC']),
        ]);
    }

    private function handleSave(Quiz $quiz, Request $request, bool $isNew): Response
    {
        if (!$this->isCsrfTokenValid('admin_quiz_save', (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('admin_quiz_index');
        }

        $title = trim((string) $request->request->get('title', ''));
        if ($title === '') {
            $this->addFlash('error', 'Le titre est obligatoire.');

            return $this->renderForm($quiz);
        }

        $type = trim((string) $request->request->get('type', Quiz::TYPE_QUIZ));
        $status = trim((string) $request->request->get('status', Quiz::STATUS_DRAFT));
        $quiz->setTitle(mb_substr($title, 0, 255));
        $quiz->setDescription(trim((string) $request->request->get('description', '')) ?: null);
        $quiz->setType($type);
        $quiz->setStatus($status);

        $passing = $request->request->get('passing_score_percent');
        $quiz->setPassingScorePercent($passing !== '' && $passing !== null ? max(0, min(100, (int) $passing)) : null);

        $maxAttempts = $request->request->get('max_attempts');
        $quiz->setMaxAttempts($maxAttempts !== '' && $maxAttempts !== null ? (int) $maxAttempts : null);

        $dueRaw = trim((string) $request->request->get('due_at', ''));
        if ($dueRaw !== '') {
            try {
                $quiz->setDueAt(new \DateTimeImmutable($dueRaw));
            } catch (\Throwable) {
                $quiz->setDueAt(null);
            }
        } else {
            $quiz->setDueAt(null);
        }

        $quiz->setIsRequiredForCompletion($request->request->getBoolean('is_required_for_completion'));
        $quiz->setPublishEvaluation($request->request->getBoolean('publish_evaluation'));
        $quiz->setEvaluationMaxScore((float) ($request->request->get('evaluation_max_score') ?: 20.0));

        $lessonId = (int) $request->request->get('lesson_id', 0);
        $moduleId = (int) $request->request->get('module_id', 0);
        $courseId = (int) $request->request->get('course_id', 0);
        $cohortId = (int) $request->request->get('cohort_id', 0);

        $quiz->setLesson($lessonId > 0 ? $this->em->getRepository(Lesson::class)->find($lessonId) : null);
        $quiz->setModule($moduleId > 0 ? $this->em->getRepository(Module::class)->find($moduleId) : null);
        $quiz->setCourse($courseId > 0 ? $this->em->getRepository(Course::class)->find($courseId) : null);
        $quiz->setCohort($cohortId > 0 ? $this->em->getRepository(Cohort::class)->find($cohortId) : null);

        $questionsJson = (string) $request->request->get('questions_json', '[]');
        $decoded = json_decode($questionsJson, true);
        if (is_array($decoded)) {
            foreach ($quiz->getQuestions()->toArray() as $existing) {
                $quiz->removeQuestion($existing);
            }

            foreach ($decoded as $pos => $qData) {
                if (!is_array($qData) || trim((string) ($qData['text'] ?? '')) === '') {
                    continue;
                }
                $question = new QuizQuestion();
                $question->setText(trim((string) $qData['text']));
                $question->setType((string) ($qData['type'] ?? QuizQuestion::TYPE_SINGLE_CHOICE));
                $question->setPoints((float) ($qData['points'] ?? 1.0));
                $question->setPosition((int) $pos);
                $question->setExplanation(trim((string) ($qData['explanation'] ?? '')) ?: null);
                $question->setGradingRubric(trim((string) ($qData['grading_rubric'] ?? '')) ?: null);
                $question->setIsRequired((bool) ($qData['is_required'] ?? true));

                if ($question->isAutoGraded() && is_array($qData['options'] ?? null)) {
                    foreach ($qData['options'] as $oData) {
                        if (!is_array($oData) || trim((string) ($oData['text'] ?? '')) === '') {
                            continue;
                        }
                        $opt = new QuizOption();
                        $opt->setText(trim((string) $oData['text']));
                        $opt->setIsCorrect((bool) ($oData['is_correct'] ?? false));
                        $question->addOption($opt);
                    }
                }

                $quiz->addQuestion($question);
            }
        }

        if ($isNew) {
            $this->em->persist($quiz);
        }
        $this->em->flush();

        $this->addFlash('success', sprintf('« %s » enregistré avec succès.', (string) $quiz->getTitle()));

        return $this->redirectToRoute('admin_quiz_edit', ['id' => $quiz->getId()]);
    }
}
