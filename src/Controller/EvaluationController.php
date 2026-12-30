<?php

namespace App\Controller;

use App\Entity\Evaluation;
use App\Entity\Quiz;
use App\Entity\User;
use App\Repository\QuizAttemptRepository;
use App\Repository\QuizRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/evaluation', name: 'evaluation_')]
class EvaluationController extends AbstractController
{
    #[Route('/', name: 'index')]
    public function index(QuizRepository $quizRepository, QuizAttemptRepository $attemptRepository): Response
    {
        /** @var User|null $user */
        $user = $this->getUser();
        if (!$user instanceof User) {
            return $this->redirectToRoute('login');
        }

        $cohort = $user->getCurrentCohort();
        $allPublished = $quizRepository->findBy(['status' => Quiz::STATUS_PUBLISHED], ['dueAt' => 'ASC', 'id' => 'DESC']);
        $availableQuizzes = array_values(array_filter($allPublished, static function (Quiz $q) use ($cohort): bool {
            if ($q->getCohort() === null) {
                return true;
            }

            return $cohort !== null && $q->getCohort()->getId() === $cohort->getId();
        }));

        return $this->render('evaluation/index.html.twig', [
            'available_quizzes' => $availableQuizzes,
            'recent_attempts' => $attemptRepository->findLatestForUser($user, 15),
        ]);
    }

    #[Route('/{id}', name: 'show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Evaluation $evaluation): Response
    {
        $user = $this->getUser();
        if (!$user) {
            return $this->redirectToRoute('login');
        }

        if ($evaluation->getUser() !== $user && !$this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('evaluation_index');
        }

        if (!$evaluation->isValidated() && !$this->isGranted('ROLE_ADMIN')) {
            return $this->redirectToRoute('evaluation_index');
        }

        $maxScore = $evaluation->getMaxScore() ?: 20.0;
        $score = $evaluation->getScore() ?? 0.0;
        $scaledScore = ($score / $maxScore) * 20.0;
        $percentage = (int) min(100, max(0, round(($score / $maxScore) * 100)));

        $grade = match (true) {
            $scaledScore >= 18 => 'A+',
            $scaledScore >= 16 => 'A',
            $scaledScore >= 14 => 'B',
            $scaledScore >= 12 => 'C',
            $scaledScore >= 10 => 'D',
            default => 'E',
        };

        return $this->render('evaluation/show.html.twig', [
            'evaluation' => $evaluation,
            'grade' => $grade,
            'percentage' => $percentage,
            'scaledScore' => round($scaledScore, 1),
        ]);
    }
}
