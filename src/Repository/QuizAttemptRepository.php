<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Quiz;
use App\Entity\QuizAttempt;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<QuizAttempt>
 */
class QuizAttemptRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, QuizAttempt::class);
    }

    public function findInProgress(User $user, Quiz $quiz): ?QuizAttempt
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.user = :user')
            ->andWhere('a.quiz = :quiz')
            ->andWhere('a.status = :status')
            ->setParameter('user', $user)
            ->setParameter('quiz', $quiz)
            ->setParameter('status', QuizAttempt::STATUS_IN_PROGRESS)
            ->orderBy('a.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<QuizAttempt>
     */
    public function findSubmittedForUserAndQuiz(User $user, Quiz $quiz): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.user = :user')
            ->andWhere('a.quiz = :quiz')
            ->andWhere('a.status != :inProgress')
            ->setParameter('user', $user)
            ->setParameter('quiz', $quiz)
            ->setParameter('inProgress', QuizAttempt::STATUS_IN_PROGRESS)
            ->orderBy('a.attemptNumber', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function countSubmittedForUserAndQuiz(User $user, Quiz $quiz): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.user = :user')
            ->andWhere('a.quiz = :quiz')
            ->andWhere('a.status != :inProgress')
            ->setParameter('user', $user)
            ->setParameter('quiz', $quiz)
            ->setParameter('inProgress', QuizAttempt::STATUS_IN_PROGRESS)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<QuizAttempt>
     */
    public function findPendingReviewQueue(?int $quizId = null, ?int $cohortId = null, int $limit = 50): array
    {
        $qb = $this->createQueryBuilder('a')
            ->innerJoin('a.quiz', 'q')->addSelect('q')
            ->innerJoin('a.user', 'u')->addSelect('u')
            ->andWhere('a.status = :status')
            ->setParameter('status', QuizAttempt::STATUS_PENDING_REVIEW)
            ->orderBy('a.submittedAt', 'ASC')
            ->setMaxResults($limit);

        if ($quizId !== null && $quizId > 0) {
            $qb->andWhere('q.id = :quizId')->setParameter('quizId', $quizId);
        }
        if ($cohortId !== null && $cohortId > 0) {
            $qb->andWhere('a.cohort = :cohortId')->setParameter('cohortId', $cohortId);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<QuizAttempt>
     */
    public function findRecentGraded(?int $quizId = null, ?int $cohortId = null, int $limit = 30): array
    {
        $qb = $this->createQueryBuilder('a')
            ->innerJoin('a.quiz', 'q')->addSelect('q')
            ->innerJoin('a.user', 'u')->addSelect('u')
            ->andWhere('a.status = :status')
            ->setParameter('status', QuizAttempt::STATUS_GRADED)
            ->orderBy('a.gradedAt', 'DESC')
            ->setMaxResults($limit);

        if ($quizId !== null && $quizId > 0) {
            $qb->andWhere('q.id = :quizId')->setParameter('quizId', $quizId);
        }
        if ($cohortId !== null && $cohortId > 0) {
            $qb->andWhere('a.cohort = :cohortId')->setParameter('cohortId', $cohortId);
        }

        return $qb->getQuery()->getResult();
    }

    public function countPendingReviews(): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.status = :status')
            ->setParameter('status', QuizAttempt::STATUS_PENDING_REVIEW)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findNextPendingAfter(int $excludeAttemptId): ?QuizAttempt
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.status = :status')
            ->andWhere('a.id != :excludeId')
            ->setParameter('status', QuizAttempt::STATUS_PENDING_REVIEW)
            ->setParameter('excludeId', $excludeAttemptId)
            ->orderBy('a.submittedAt', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<QuizAttempt>
     */
    public function findLatestForUser(User $user, int $limit = 30): array
    {
        return $this->createQueryBuilder('a')
            ->innerJoin('a.quiz', 'q')->addSelect('q')
            ->andWhere('a.user = :user')
            ->andWhere('a.status != :inProgress')
            ->setParameter('user', $user)
            ->setParameter('inProgress', QuizAttempt::STATUS_IN_PROGRESS)
            ->orderBy('a.submittedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
