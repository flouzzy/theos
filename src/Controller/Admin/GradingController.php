<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\QuizAttempt;
use App\Entity\User;
use App\Repository\CohortRepository;
use App\Repository\QuizAttemptRepository;
use App\Repository\QuizRepository;
use App\Service\QuizGradingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/grading', name: 'admin_grading_')]
final class GradingController extends AbstractController
{
    public function __construct(
        private readonly QuizAttemptRepository $attemptRepository,
        private readonly QuizRepository $quizRepository,
        private readonly CohortRepository $cohortRepository,
        private readonly QuizGradingService $gradingService,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $quizId = $request->query->getInt('quiz') ?: null;
        $cohortId = $request->query->getInt('cohort') ?: null;
        $tab = $request->query->getString('tab', 'pending');

        return $this->render('admin/grading/index.html.twig', [
            'tab' => $tab,
            'pending_attempts' => $this->attemptRepository->findPendingReviewQueue($quizId, $cohortId, 60),
            'graded_attempts' => $this->attemptRepository->findRecentGraded($quizId, $cohortId, 40),
            'pending_count' => $this->attemptRepository->countPendingReviews(),
            'quizzes' => $this->quizRepository->findBy([], ['title' => 'ASC']),
            'cohorts' => $this->cohortRepository->findBy([], ['year' => 'DESC', 'title' => 'ASC']),
            'selected_quiz' => $quizId,
            'selected_cohort' => $cohortId,
        ]);
    }

    #[Route('/{id}', name: 'review', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function review(QuizAttempt $attempt, Request $request): Response
    {
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('admin_grade_attempt_' . $attempt->getId(), (string) $request->request->get('_token', ''))) {
                $this->addFlash('error', 'Jeton de sécurité invalide.');

                return $this->redirectToRoute('admin_grading_review', ['id' => $attempt->getId()]);
            }

            /** @var User|null $grader */
            $grader = $this->getUser();
            if (!$grader instanceof User) {
                throw $this->createAccessDeniedException();
            }

            $pointsInput = $request->request->all('points');
            $feedbackInput = $request->request->all('feedback');
            $globalFeedback = (string) $request->request->get('global_feedback', '');

            $this->gradingService->finalizeManualGrading(
                $attempt,
                $grader,
                $pointsInput,
                $feedbackInput,
                $globalFeedback
            );

            $this->addFlash('success', sprintf(
                'Copie de %s corrigée et publiée (%s%%).',
                $attempt->getUser()?->getFullname() ?? 'l\'étudiant',
                $attempt->getPercentage()
            ));

            if ($request->request->get('action') === 'save_and_next') {
                $next = $this->attemptRepository->findNextPendingAfter((int) $attempt->getId());
                if ($next instanceof QuizAttempt) {
                    return $this->redirectToRoute('admin_grading_review', ['id' => $next->getId()]);
                }
            }

            return $this->redirectToRoute('admin_grading_index');
        }

        return $this->render('admin/grading/review.html.twig', [
            'attempt' => $attempt,
            'quiz' => $attempt->getQuiz(),
            'next_pending' => $this->attemptRepository->findNextPendingAfter((int) $attempt->getId()),
        ]);
    }
}
