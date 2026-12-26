<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Quiz;
use App\Entity\QuizAttempt;
use App\Entity\QuizQuestion;
use App\Entity\User;
use App\Repository\QuizAttemptRepository;
use App\Service\QuizGradingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/quiz', name: 'quiz_')]
final class QuizController extends AbstractController
{
    private const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;
    private const ALLOWED_UPLOAD_MIMES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public function __construct(
        private readonly QuizGradingService $gradingService,
        private readonly QuizAttemptRepository $attemptRepository,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    #[Route('/{id}', name: 'take', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function take(Quiz $quiz): Response
    {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        if (!$quiz->isPublished() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createNotFoundException('Ce quiz n\'est pas disponible.');
        }

        $previousAttempts = $this->attemptRepository->findSubmittedForUserAndQuiz($user, $quiz);
        $maxAttempts = $quiz->getMaxAttempts();
        $canStartNew = $maxAttempts === null || count($previousAttempts) < $maxAttempts;

        $draft = null;
        if ($canStartNew) {
            $draft = $this->gradingService->getOrCreateDraftAttempt($user, $quiz);
        } elseif ($previousAttempts !== []) {
            return $this->redirectToRoute('quiz_attempt_result', ['id' => $previousAttempts[0]->getId()]);
        }

        return $this->render('quiz/take.html.twig', [
            'quiz' => $quiz,
            'attempt' => $draft,
            'previous_attempts' => $previousAttempts,
            'can_start_new' => $canStartNew,
        ]);
    }

    #[Route('/{id}/autosave', name: 'autosave', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function autosave(Quiz $quiz, Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user instanceof User) {
            return new JsonResponse(['ok' => false, 'error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['ok' => false, 'error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }

        if (!$this->isCsrfTokenValid('quiz_submit_' . $quiz->getId(), (string) ($payload['_token'] ?? ''))) {
            return new JsonResponse(['ok' => false, 'error' => 'Invalid CSRF'], Response::HTTP_FORBIDDEN);
        }

        $draft = $this->attemptRepository->findInProgress($user, $quiz);
        if (!$draft instanceof QuizAttempt) {
            return new JsonResponse(['ok' => false, 'error' => 'No active draft'], Response::HTTP_NOT_FOUND);
        }

        $answers = is_array($payload['answers'] ?? null) ? $payload['answers'] : [];
        $this->gradingService->saveDraftAnswers($draft, $answers);

        return new JsonResponse([
            'ok' => true,
            'saved_at' => (new \DateTimeImmutable())->format('H:i:s'),
        ]);
    }

    #[Route('/{id}/submit', name: 'submit', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function submit(Quiz $quiz, Request $request): Response
    {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        if (!$this->isCsrfTokenValid('quiz_submit_' . $quiz->getId(), (string) $request->request->get('_token', ''))) {
            $this->addFlash('error', 'Jeton de sécurité invalide. Veuillez réessayer.');

            return $this->redirectToRoute('quiz_take', ['id' => $quiz->getId()]);
        }

        $previousCount = $this->attemptRepository->countSubmittedForUserAndQuiz($user, $quiz);
        if ($quiz->getMaxAttempts() !== null && $previousCount >= $quiz->getMaxAttempts()) {
            $this->addFlash('error', 'Nombre maximal de tentatives atteint pour cette évaluation.');

            return $this->redirectToRoute('quiz_take', ['id' => $quiz->getId()]);
        }

        $draft = $this->gradingService->getOrCreateDraftAttempt($user, $quiz);
        $rawAnswers = $request->request->all('answers');
        $uploadedFiles = $this->handleQuestionFileUploads($quiz, $request);

        $attempt = $this->gradingService->submitAttempt($draft, $rawAnswers, $uploadedFiles);

        if ($attempt->getStatus() === QuizAttempt::STATUS_PENDING_REVIEW) {
            $this->addFlash('success', 'Copie envoyée. Vos QCM sont déjà corrigés et vos réponses ouvertes ont été transmises à votre enseignant.');
        } else {
            $this->addFlash('success', sprintf('Correction terminée : %d%% de réussite.', $attempt->getPercentage()));
        }

        return $this->redirectToRoute('quiz_attempt_result', ['id' => $attempt->getId()]);
    }

    #[Route('/attempt/{id}', name: 'attempt_result', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function result(QuizAttempt $attempt): Response
    {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        if ($attempt->getUser()?->getId() !== $user->getId() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        $quiz = $attempt->getQuiz();
        $previousAttempts = $quiz instanceof Quiz
            ? $this->attemptRepository->findSubmittedForUserAndQuiz($attempt->getUser() ?? $user, $quiz)
            : [];
        $canRetry = $quiz instanceof Quiz && ($quiz->getMaxAttempts() === null || count($previousAttempts) < $quiz->getMaxAttempts());

        return $this->render('quiz/result.html.twig', [
            'attempt' => $attempt,
            'quiz' => $quiz,
            'can_retry' => $canRetry,
        ]);
    }

    /** @return array<int, string> */
    private function handleQuestionFileUploads(Quiz $quiz, Request $request): array
    {
        $saved = [];
        $files = $request->files->all('files');
        if (!is_array($files)) {
            return $saved;
        }

        $uploadDir = $this->projectDir . '/public/uploads/quiz_submissions';
        foreach ($quiz->getQuestions() as $question) {
            $qid = $question->getId();
            if ($qid === null || $question->getType() !== QuizQuestion::TYPE_FILE_UPLOAD) {
                continue;
            }
            $file = $files[$qid] ?? null;
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                continue;
            }
            if ($file->getSize() > self::MAX_UPLOAD_BYTES) {
                continue;
            }
            $mime = (string) $file->getMimeType();
            if (!array_key_exists($mime, self::ALLOWED_UPLOAD_MIMES)) {
                continue;
            }
            if (!is_dir($uploadDir)) {
                @mkdir($uploadDir, 0755, true);
            }
            $ext = self::ALLOWED_UPLOAD_MIMES[$mime];
            $filename = sprintf('q%d_%s.%s', $qid, bin2hex(random_bytes(8)), $ext);
            $file->move($uploadDir, $filename);
            $saved[$qid] = 'uploads/quiz_submissions/' . $filename;
        }

        return $saved;
    }
}
