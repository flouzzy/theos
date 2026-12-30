<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\Cohort;
use App\Entity\Evaluation;
use App\Entity\McpApiToken;
use App\Entity\McpGradeAuditLog;
use App\Entity\Quiz;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Curated MCP tool handler for student assessment grades.
 * Strictly limited to minimal student identity (opaque student_id, firstname, lastname, cohort),
 * assessment results, and confirmed/audited grade entry with optimistic locking.
 * Zero emails, zero messages, zero payments, zero notifications, zero direct deletion.
 */
final class McpGradeToolHandler
{
    public const CONFIRM_SET_GRADE = 'SET_GRADE';
    public const CONFIRM_VALIDATE_GRADE = 'VALIDATE_GRADE';
    public const CONFIRM_CANCEL_GRADE = 'CANCEL_GRADE';

    private const PARIS_TZ = 'Europe/Paris';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly McpStudentIdCodec $studentIdCodec,
    ) {
    }

    /**
     * Aggregated results for a single assessment (zero student PII).
     *
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function listAssessmentResults(array $args, ?McpApiToken $token = null): array
    {
        $assessmentId = (int) ($args['assessment_id'] ?? 0);
        if ($assessmentId <= 0) {
            return ['ok' => false, 'error' => 'Le paramètre "assessment_id" est requis.'];
        }

        $assessment = $this->em->getRepository(Quiz::class)->find($assessmentId);
        if (!$assessment instanceof Quiz) {
            return ['ok' => false, 'error' => sprintf('Évaluation #%d introuvable.', $assessmentId)];
        }

        $cohortFilter = null;
        if (isset($args['cohort_id']) && $args['cohort_id'] !== null && $args['cohort_id'] !== '') {
            $cohortId = (int) $args['cohort_id'];
            $cohortFilter = $this->em->getRepository(Cohort::class)->find($cohortId);
            if (!$cohortFilter instanceof Cohort) {
                return ['ok' => false, 'error' => sprintf('Cohorte #%d introuvable.', $cohortId)];
            }
        }

        $qb = $this->em->getRepository(Evaluation::class)->createQueryBuilder('e')
            ->where('e.quiz = :quiz')
            ->setParameter('quiz', $assessment);

        if ($cohortFilter instanceof Cohort) {
            $qb->andWhere('e.cohort = :cohort')->setParameter('cohort', $cohortFilter);
        }

        /** @var list<Evaluation> $evaluations */
        $evaluations = $qb->getQuery()->getResult();

        $draftCount = 0;
        $validatedCount = 0;
        $cancelledCount = 0;
        $activeScores = [];
        $gradedUserIds = [];

        foreach ($evaluations as $eval) {
            $status = $eval->getStatus();
            if ($status === Evaluation::STATUS_CANCELLED) {
                $cancelledCount++;
                continue;
            }
            if ($status === Evaluation::STATUS_DRAFT) {
                $draftCount++;
            } else {
                $validatedCount++;
            }

            if ($eval->getScore() !== null) {
                $activeScores[] = (float) $eval->getScore();
            }
            $u = $eval->getUser();
            if ($u instanceof User && $u->getId() !== null) {
                $gradedUserIds[$u->getId()] = true;
            }
        }

        $activeCount = count($activeScores);
        $average = $activeCount > 0 ? round(array_sum($activeScores) / $activeCount, 2) : null;
        $min = $activeCount > 0 ? min($activeScores) : null;
        $max = $activeCount > 0 ? max($activeScores) : null;

        $targetCohort = $cohortFilter ?? $assessment->getCohort();
        $ungradedCount = null;
        if ($targetCohort instanceof Cohort) {
            $ungradedCount = 0;
            foreach ($targetCohort->getUsers() as $cohortUser) {
                $uid = $cohortUser->getId();
                if ($uid !== null && !isset($gradedUserIds[$uid])) {
                    $ungradedCount++;
                }
            }
        }

        return [
            'ok' => true,
            'data' => [
                'assessment' => [
                    'id' => $assessment->getId(),
                    'title' => $assessment->getTitle(),
                    'type' => $assessment->getType(),
                    'scale' => $assessment->getEvaluationMaxScore(),
                    'course' => $assessment->getCourse() ? [
                        'id' => $assessment->getCourse()->getId(),
                        'title' => $assessment->getCourse()->getTitle(),
                    ] : null,
                    'module' => $assessment->getModule() ? [
                        'id' => $assessment->getModule()->getId(),
                        'title' => $assessment->getModule()->getTitle(),
                    ] : null,
                    'cohort' => $assessment->getCohort() ? [
                        'id' => $assessment->getCohort()->getId(),
                        'title' => $assessment->getCohort()->getTitle(),
                        'year' => $assessment->getCohort()->getYear(),
                    ] : null,
                ],
                'cohort_filter' => $cohortFilter ? [
                    'id' => $cohortFilter->getId(),
                    'title' => $cohortFilter->getTitle(),
                    'year' => $cohortFilter->getYear(),
                ] : null,
                'grades_count' => $activeCount,
                'by_status' => [
                    'draft' => $draftCount,
                    'validated' => $validatedCount,
                    'cancelled' => $cancelledCount,
                ],
                'average' => $average,
                'min' => $min,
                'max' => $max,
                'ungraded_cohort_students_count' => $ungradedCount,
            ],
        ];
    }

    /**
     * Minimal list of students in a cohort (opaque student_id, firstname, lastname only).
     *
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function listStudentsByCohort(array $args, ?McpApiToken $token = null): array
    {
        $cohortId = (int) ($args['cohort_id'] ?? 0);
        if ($cohortId <= 0) {
            return ['ok' => false, 'error' => 'Le paramètre "cohort_id" est requis.'];
        }

        $cohort = $this->em->getRepository(Cohort::class)->find($cohortId);
        if (!$cohort instanceof Cohort) {
            return ['ok' => false, 'error' => sprintf('Cohorte #%d introuvable.', $cohortId)];
        }

        $search = isset($args['search']) && is_string($args['search']) ? mb_strtolower(trim($args['search']), 'UTF-8') : '';

        $students = [];
        foreach ($cohort->getUsers() as $user) {
            $uid = $user->getId();
            if ($uid === null) {
                continue;
            }

            [$firstname, $lastname] = $this->extractMinimalNames($user);

            if ($search !== '') {
                $haystack = mb_strtolower($firstname . ' ' . $lastname . ' ' . $lastname . ' ' . $firstname, 'UTF-8');
                if (!str_contains($haystack, $search)) {
                    continue;
                }
            }

            $students[] = [
                'student_id' => $this->studentIdCodec->encode($uid),
                'firstname' => $firstname,
                'lastname' => $lastname,
            ];
        }

        usort($students, static function (array $a, array $b): int {
            $cmp = strcasecmp($a['lastname'], $b['lastname']);

            return $cmp !== 0 ? $cmp : strcasecmp($a['firstname'], $b['firstname']);
        });

        return [
            'ok' => true,
            'data' => [
                'cohort' => [
                    'id' => $cohort->getId(),
                    'title' => $cohort->getTitle(),
                    'year' => $cohort->getYear(),
                ],
                'count' => count($students),
                'students' => $students,
            ],
        ];
    }

    /**
     * Grades of a single student (no bulk export, minimal identity only).
     *
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string}
     */
    public function getStudentGrades(array $args, ?McpApiToken $token = null): array
    {
        $rawStudentId = is_string($args['student_id'] ?? null) ? trim($args['student_id']) : '';
        if ($rawStudentId === '') {
            return ['ok' => false, 'error' => 'Le paramètre "student_id" est requis.'];
        }

        $user = $this->resolveStudent($rawStudentId);
        if (!$user instanceof User || $user->getId() === null) {
            return ['ok' => false, 'error' => 'Apprenant introuvable pour cet identifiant.'];
        }

        $cohortFilter = null;
        if (isset($args['cohort_id']) && $args['cohort_id'] !== null && $args['cohort_id'] !== '') {
            $cohortId = (int) $args['cohort_id'];
            $cohortFilter = $this->em->getRepository(Cohort::class)->find($cohortId);
            if (!$cohortFilter instanceof Cohort) {
                return ['ok' => false, 'error' => sprintf('Cohorte #%d introuvable.', $cohortId)];
            }
        }

        $qb = $this->em->getRepository(Evaluation::class)->createQueryBuilder('e')
            ->leftJoin('e.quiz', 'q')
            ->addSelect('q')
            ->where('e.user = :user')
            ->setParameter('user', $user)
            ->orderBy('e.updatedAt', 'DESC')
            ->addOrderBy('e.id', 'DESC');

        if ($cohortFilter instanceof Cohort) {
            $qb->andWhere('e.cohort = :cohort')->setParameter('cohort', $cohortFilter);
        }

        /** @var list<Evaluation> $evaluations */
        $evaluations = $qb->getQuery()->getResult();

        [$firstname, $lastname] = $this->extractMinimalNames($user);
        $displayCohort = $cohortFilter ?? $user->getCurrentCohort() ?? ($user->getCohorts()->last() ?: null);

        $grades = [];
        foreach ($evaluations as $eval) {
            $quiz = $eval->getQuiz();
            $grades[] = [
                'assessment' => [
                    'id' => $quiz?->getId(),
                    'title' => $quiz?->getTitle() ?? $eval->getTitle(),
                    'type' => $quiz?->getType() ?? 'evaluation',
                ],
                'grade_value' => $eval->getScore(),
                'grade_scale' => $eval->getMaxScore(),
                'status' => $eval->getStatus(),
                'source' => $eval->getSource(),
                'reason' => $eval->getCancellationReason(),
                'updated_at' => $this->formatParisTimestamp($this->effectiveUpdatedAt($eval)),
            ];
        }

        return [
            'ok' => true,
            'data' => [
                'student' => [
                    'student_id' => $this->studentIdCodec->encode($user->getId()),
                    'firstname' => $firstname,
                    'lastname' => $lastname,
                    'cohort' => $displayCohort instanceof Cohort ? [
                        'id' => $displayCohort->getId(),
                        'title' => $displayCohort->getTitle(),
                        'year' => $displayCohort->getYear(),
                    ] : null,
                ],
                'count' => count($grades),
                'grades' => $grades,
            ],
        ];
    }

    /**
     * Create or update a student grade (always starts in draft status, optimistic locking, explicit confirmation, full audit).
     *
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, error_data?: array<string, mixed>, audit_diff?: array<string, mixed>}
     */
    public function setStudentGrade(array $args, ?McpApiToken $token = null): array
    {
        $rawStudentId = is_string($args['student_id'] ?? null) ? trim($args['student_id']) : '';
        $decodedUserId = $rawStudentId !== '' ? $this->studentIdCodec->decode($rawStudentId) : null;
        $assessmentId = isset($args['assessment_id']) && is_numeric($args['assessment_id']) ? (int) $args['assessment_id'] : null;
        $gradeValue = isset($args['grade_value']) && is_numeric($args['grade_value']) ? (float) $args['grade_value'] : null;
        $gradeScale = isset($args['grade_scale']) && is_numeric($args['grade_scale']) ? (float) $args['grade_scale'] : null;
        $source = is_string($args['source'] ?? null) ? trim($args['source']) : '';
        $confirm = is_string($args['confirm'] ?? null) ? $args['confirm'] : '';
        $expectedUpdatedAtRaw = isset($args['expected_updated_at']) && is_string($args['expected_updated_at'])
            ? trim($args['expected_updated_at'])
            : null;
        if ($expectedUpdatedAtRaw === '') {
            $expectedUpdatedAtRaw = null;
        }

        if ($confirm !== self::CONFIRM_SET_GRADE) {
            return $this->refuse(
                token: $token,
                toolName: 'set_student_grade',
                studentId: $decodedUserId,
                assessmentId: $assessmentId,
                previousValue: null,
                newValue: $gradeValue,
                gradeScale: $gradeScale,
                previousStatus: null,
                newStatus: null,
                source: $source !== '' ? $source : null,
                reason: null,
                error: sprintf('Confirmation explicite requise : le paramètre "confirm" doit valoir exactement "%s".', self::CONFIRM_SET_GRADE),
            );
        }

        if ($source === '') {
            return $this->refuse(
                $token,
                'set_student_grade',
                $decodedUserId,
                $assessmentId,
                null,
                $gradeValue,
                $gradeScale,
                null,
                null,
                null,
                null,
                'Le paramètre "source" (provenance de la note) est obligatoire et ne peut pas être vide.',
            );
        }

        if ($gradeScale === null || $gradeScale <= 0.0 || !is_finite($gradeScale)) {
            return $this->refuse(
                $token,
                'set_student_grade',
                $decodedUserId,
                $assessmentId,
                null,
                $gradeValue,
                $gradeScale,
                null,
                null,
                $source,
                null,
                'Le barème "grade_scale" est obligatoire et doit être strictement supérieur à 0.',
            );
        }

        if ($gradeValue === null || !is_finite($gradeValue) || $gradeValue < 0.0 || $gradeValue > $gradeScale) {
            return $this->refuse(
                $token,
                'set_student_grade',
                $decodedUserId,
                $assessmentId,
                null,
                $gradeValue,
                $gradeScale,
                null,
                null,
                $source,
                null,
                sprintf('Note invalide : "grade_value" (%s) doit être comprise entre 0 et "grade_scale" (%s).', (string) ($gradeValue ?? 'null'), (string) $gradeScale),
            );
        }

        $user = $decodedUserId !== null ? $this->em->getRepository(User::class)->find($decodedUserId) : null;
        if (!$user instanceof User || $user->getId() === null) {
            return $this->refuse(
                $token,
                'set_student_grade',
                $decodedUserId,
                $assessmentId,
                null,
                $gradeValue,
                $gradeScale,
                null,
                null,
                $source,
                null,
                'Apprenant introuvable pour cet identifiant.',
            );
        }

        $assessment = ($assessmentId !== null && $assessmentId > 0)
            ? $this->em->getRepository(Quiz::class)->find($assessmentId)
            : null;
        if (!$assessment instanceof Quiz || $assessment->getId() === null) {
            return $this->refuse(
                $token,
                'set_student_grade',
                $user->getId(),
                $assessmentId,
                null,
                $gradeValue,
                $gradeScale,
                null,
                null,
                $source,
                null,
                sprintf('Évaluation #%d introuvable.', (int) $assessmentId),
            );
        }

        $assessmentCohort = $assessment->getCohort();
        if ($assessmentCohort instanceof Cohort && !$this->userBelongsToCohort($user, $assessmentCohort)) {
            return $this->refuse(
                $token,
                'set_student_grade',
                $user->getId(),
                $assessment->getId(),
                null,
                $gradeValue,
                $gradeScale,
                null,
                null,
                $source,
                null,
                sprintf('Cet apprenant n\'appartient pas à la cohorte "%s" associée à cette évaluation.', (string) $assessmentCohort->getTitle()),
            );
        }

        $existing = $this->findGradeForStudentAndAssessment($user, $assessment);

        if ($existing instanceof Evaluation) {
            $currentUpdatedAt = $this->effectiveUpdatedAt($existing);
            $currentUpdatedAtIso = $this->formatParisTimestamp($currentUpdatedAt);

            if ($expectedUpdatedAtRaw === null) {
                return $this->refuse(
                    $token,
                    'set_student_grade',
                    $user->getId(),
                    $assessment->getId(),
                    $existing->getScore(),
                    $gradeValue,
                    $gradeScale,
                    $existing->getStatus(),
                    null,
                    $source,
                    null,
                    'Une note existe déjà pour cet apprenant et cette évaluation. Fournissez "expected_updated_at" pour la corriger.',
                    ['current_updated_at' => $currentUpdatedAtIso],
                );
            }

            $expectedDt = $this->parseTimestamp($expectedUpdatedAtRaw);
            if ($expectedDt === null || $expectedDt->getTimestamp() !== $currentUpdatedAt->getTimestamp()) {
                return $this->refuse(
                    $token,
                    'set_student_grade',
                    $user->getId(),
                    $assessment->getId(),
                    $existing->getScore(),
                    $gradeValue,
                    $gradeScale,
                    $existing->getStatus(),
                    null,
                    $source,
                    null,
                    'Conflit de version (verrou optimiste) : "expected_updated_at" ne correspond pas à la version actuelle de la note.',
                    ['current_updated_at' => $currentUpdatedAtIso],
                );
            }

            $previous = [
                'grade_value' => $existing->getScore(),
                'grade_scale' => $existing->getMaxScore(),
                'status' => $existing->getStatus(),
                'source' => $existing->getSource(),
                'updated_at' => $currentUpdatedAtIso,
            ];

            $existing->setScore($gradeValue);
            $existing->setMaxScore($gradeScale);
            $existing->setSource($source);
            $existing->setStatus(Evaluation::STATUS_DRAFT);
            $existing->setCancellationReason(null);
            $existing->setTitle((string) $assessment->getTitle());
            if ($existing->getCohort() === null) {
                $existing->setCohort($assessmentCohort ?? $user->getCurrentCohort() ?? ($user->getCohorts()->last() ?: null));
            }

            $this->em->flush();

            $newUpdatedAtIso = $this->formatParisTimestamp($this->effectiveUpdatedAt($existing));

            $this->recordGradeAudit(
                token: $token,
                toolName: 'set_student_grade',
                studentId: $user->getId(),
                assessmentId: $assessment->getId(),
                previousValue: $previous['grade_value'],
                newValue: $gradeValue,
                gradeScale: $gradeScale,
                previousStatus: $previous['status'],
                newStatus: Evaluation::STATUS_DRAFT,
                source: $source,
                reason: null,
                result: McpGradeAuditLog::RESULT_SUCCESS,
                refusalReason: null,
            );

            return [
                'ok' => true,
                'data' => [
                    'action' => 'updated',
                    'grade' => [
                        'student_id' => $this->studentIdCodec->encode($user->getId()),
                        'assessment_id' => $assessment->getId(),
                        'assessment_title' => $assessment->getTitle(),
                        'grade_value' => $existing->getScore(),
                        'grade_scale' => $existing->getMaxScore(),
                        'status' => $existing->getStatus(),
                        'source' => $existing->getSource(),
                        'updated_at' => $newUpdatedAtIso,
                    ],
                    'previous' => $previous,
                ],
                'audit_diff' => [
                    'action' => 'updated',
                    'student_id' => $user->getId(),
                    'assessment_id' => $assessment->getId(),
                    'before' => $previous['grade_value'],
                    'after' => $gradeValue,
                    'scale' => $gradeScale,
                ],
            ];
        }

        // Creation path
        if ($expectedUpdatedAtRaw !== null) {
            return $this->refuse(
                $token,
                'set_student_grade',
                $user->getId(),
                $assessment->getId(),
                null,
                $gradeValue,
                $gradeScale,
                null,
                null,
                $source,
                null,
                'Aucune note existante pour cet apprenant et cette évaluation : omettez "expected_updated_at" pour une création.',
            );
        }

        $evaluation = new Evaluation();
        $evaluation->setUser($user);
        $evaluation->setQuiz($assessment);
        $evaluation->setCohort($assessmentCohort ?? $user->getCurrentCohort() ?? ($user->getCohorts()->last() ?: null));
        $evaluation->setTitle((string) $assessment->getTitle());
        $evaluation->setScore($gradeValue);
        $evaluation->setMaxScore($gradeScale);
        $evaluation->setStatus(Evaluation::STATUS_DRAFT);
        $evaluation->setSource($source);

        $this->em->persist($evaluation);
        $this->em->flush();

        $newUpdatedAtIso = $this->formatParisTimestamp($this->effectiveUpdatedAt($evaluation));

        $this->recordGradeAudit(
            token: $token,
            toolName: 'set_student_grade',
            studentId: $user->getId(),
            assessmentId: $assessment->getId(),
            previousValue: null,
            newValue: $gradeValue,
            gradeScale: $gradeScale,
            previousStatus: null,
            newStatus: Evaluation::STATUS_DRAFT,
            source: $source,
            reason: null,
            result: McpGradeAuditLog::RESULT_SUCCESS,
            refusalReason: null,
        );

        return [
            'ok' => true,
            'data' => [
                'action' => 'created',
                'grade' => [
                    'student_id' => $this->studentIdCodec->encode($user->getId()),
                    'assessment_id' => $assessment->getId(),
                    'assessment_title' => $assessment->getTitle(),
                    'grade_value' => $evaluation->getScore(),
                    'grade_scale' => $evaluation->getMaxScore(),
                    'status' => $evaluation->getStatus(),
                    'source' => $evaluation->getSource(),
                    'updated_at' => $newUpdatedAtIso,
                ],
                'previous' => null,
            ],
            'audit_diff' => [
                'action' => 'created',
                'student_id' => $user->getId(),
                'assessment_id' => $assessment->getId(),
                'before' => null,
                'after' => $gradeValue,
                'scale' => $gradeScale,
            ],
        ];
    }

    /**
     * Validate or cancel a grade (with mandatory reason when cancelled, optimistic locking, explicit confirmation, full audit).
     *
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, error_data?: array<string, mixed>, audit_diff?: array<string, mixed>}
     */
    public function setGradeStatus(array $args, ?McpApiToken $token = null): array
    {
        $rawStudentId = is_string($args['student_id'] ?? null) ? trim($args['student_id']) : '';
        $decodedUserId = $rawStudentId !== '' ? $this->studentIdCodec->decode($rawStudentId) : null;
        $assessmentId = isset($args['assessment_id']) && is_numeric($args['assessment_id']) ? (int) $args['assessment_id'] : null;
        $status = is_string($args['status'] ?? null) ? trim($args['status']) : '';
        $reason = is_string($args['reason'] ?? null) ? trim($args['reason']) : '';
        $confirm = is_string($args['confirm'] ?? null) ? $args['confirm'] : '';
        $expectedUpdatedAtRaw = isset($args['expected_updated_at']) && is_string($args['expected_updated_at'])
            ? trim($args['expected_updated_at'])
            : '';

        if (!in_array($status, [Evaluation::STATUS_VALIDATED, Evaluation::STATUS_CANCELLED], true)) {
            return $this->refuse(
                $token,
                'set_grade_status',
                $decodedUserId,
                $assessmentId,
                null,
                null,
                null,
                null,
                $status !== '' ? $status : null,
                null,
                $reason !== '' ? $reason : null,
                'Statut cible invalide : seules les valeurs "validated" et "cancelled" sont autorisées.',
            );
        }

        $expectedConfirm = $status === Evaluation::STATUS_VALIDATED
            ? self::CONFIRM_VALIDATE_GRADE
            : self::CONFIRM_CANCEL_GRADE;

        if ($confirm !== $expectedConfirm) {
            return $this->refuse(
                $token,
                'set_grade_status',
                $decodedUserId,
                $assessmentId,
                null,
                null,
                null,
                null,
                $status,
                null,
                $reason !== '' ? $reason : null,
                sprintf('Confirmation explicite requise : le paramètre "confirm" doit valoir exactement "%s".', $expectedConfirm),
            );
        }

        if ($status === Evaluation::STATUS_CANCELLED && $reason === '') {
            return $this->refuse(
                $token,
                'set_grade_status',
                $decodedUserId,
                $assessmentId,
                null,
                null,
                null,
                null,
                $status,
                null,
                null,
                'Un motif ("reason") est obligatoire pour annuler une note.',
            );
        }

        $user = $decodedUserId !== null ? $this->em->getRepository(User::class)->find($decodedUserId) : null;
        if (!$user instanceof User || $user->getId() === null) {
            return $this->refuse(
                $token,
                'set_grade_status',
                $decodedUserId,
                $assessmentId,
                null,
                null,
                null,
                null,
                $status,
                null,
                $reason !== '' ? $reason : null,
                'Apprenant introuvable pour cet identifiant.',
            );
        }

        $assessment = ($assessmentId !== null && $assessmentId > 0)
            ? $this->em->getRepository(Quiz::class)->find($assessmentId)
            : null;
        if (!$assessment instanceof Quiz || $assessment->getId() === null) {
            return $this->refuse(
                $token,
                'set_grade_status',
                $user->getId(),
                $assessmentId,
                null,
                null,
                null,
                null,
                $status,
                null,
                $reason !== '' ? $reason : null,
                sprintf('Évaluation #%d introuvable.', (int) $assessmentId),
            );
        }

        $evaluation = $this->findGradeForStudentAndAssessment($user, $assessment);
        if (!$evaluation instanceof Evaluation) {
            return $this->refuse(
                $token,
                'set_grade_status',
                $user->getId(),
                $assessment->getId(),
                null,
                null,
                null,
                null,
                $status,
                null,
                $reason !== '' ? $reason : null,
                'Aucune note trouvée pour cet apprenant et cette évaluation.',
            );
        }

        $currentUpdatedAt = $this->effectiveUpdatedAt($evaluation);
        $currentUpdatedAtIso = $this->formatParisTimestamp($currentUpdatedAt);
        $expectedDt = $expectedUpdatedAtRaw !== '' ? $this->parseTimestamp($expectedUpdatedAtRaw) : null;

        if ($expectedDt === null || $expectedDt->getTimestamp() !== $currentUpdatedAt->getTimestamp()) {
            return $this->refuse(
                $token,
                'set_grade_status',
                $user->getId(),
                $assessment->getId(),
                $evaluation->getScore(),
                $evaluation->getScore(),
                $evaluation->getMaxScore(),
                $evaluation->getStatus(),
                $status,
                $evaluation->getSource(),
                $reason !== '' ? $reason : null,
                'Conflit de version (verrou optimiste) : "expected_updated_at" ne correspond pas à la version actuelle de la note.',
                ['current_updated_at' => $currentUpdatedAtIso],
            );
        }

        $previousStatus = $evaluation->getStatus();
        $evaluation->setStatus($status);
        $evaluation->setCancellationReason($status === Evaluation::STATUS_CANCELLED ? $reason : null);

        $this->em->flush();

        $newUpdatedAtIso = $this->formatParisTimestamp($this->effectiveUpdatedAt($evaluation));

        $this->recordGradeAudit(
            token: $token,
            toolName: 'set_grade_status',
            studentId: $user->getId(),
            assessmentId: $assessment->getId(),
            previousValue: $evaluation->getScore(),
            newValue: $evaluation->getScore(),
            gradeScale: $evaluation->getMaxScore(),
            previousStatus: $previousStatus,
            newStatus: $status,
            source: $evaluation->getSource(),
            reason: $status === Evaluation::STATUS_CANCELLED ? $reason : null,
            result: McpGradeAuditLog::RESULT_SUCCESS,
            refusalReason: null,
        );

        return [
            'ok' => true,
            'data' => [
                'grade' => [
                    'student_id' => $this->studentIdCodec->encode($user->getId()),
                    'assessment_id' => $assessment->getId(),
                    'assessment_title' => $assessment->getTitle(),
                    'grade_value' => $evaluation->getScore(),
                    'grade_scale' => $evaluation->getMaxScore(),
                    'status' => $evaluation->getStatus(),
                    'reason' => $evaluation->getCancellationReason(),
                    'source' => $evaluation->getSource(),
                    'updated_at' => $newUpdatedAtIso,
                ],
                'previous_status' => $previousStatus,
            ],
            'audit_diff' => [
                'action' => 'status_change',
                'student_id' => $user->getId(),
                'assessment_id' => $assessment->getId(),
                'previous_status' => $previousStatus,
                'new_status' => $status,
                'reason' => $status === Evaluation::STATUS_CANCELLED ? $reason : null,
            ],
        ];
    }

    private function resolveStudent(string $rawStudentId): ?User
    {
        $userId = $this->studentIdCodec->decode($rawStudentId);
        if ($userId === null) {
            return null;
        }

        $user = $this->em->getRepository(User::class)->find($userId);

        return $user instanceof User ? $user : null;
    }

    private function findGradeForStudentAndAssessment(User $user, Quiz $assessment): ?Evaluation
    {
        $result = $this->em->getRepository(Evaluation::class)->createQueryBuilder('e')
            ->where('e.user = :user')
            ->andWhere('e.quiz = :quiz')
            ->setParameter('user', $user)
            ->setParameter('quiz', $assessment)
            ->orderBy('e.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Evaluation ? $result : null;
    }

    private function userBelongsToCohort(User $user, Cohort $cohort): bool
    {
        if ($user->getCurrentCohort()?->getId() === $cohort->getId()) {
            return true;
        }

        foreach ($user->getCohorts() as $c) {
            if ($c->getId() === $cohort->getId()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0: string, 1: string} [firstname, lastname]
     */
    private function extractMinimalNames(User $user): array
    {
        $firstname = trim((string) ($user->getFirstname() ?? ''));
        $lastname = trim((string) ($user->getLastname() ?? ''));

        if ($firstname === '' && $lastname === '') {
            $fullname = trim((string) ($user->getFullname() ?? ''));
            if ($fullname !== '') {
                $parts = preg_split('/\s+/u', $fullname, 2) ?: [];
                $firstname = $parts[0] ?? '';
                $lastname = $parts[1] ?? '';
            }
        }

        return [$firstname, $lastname];
    }

    private function effectiveUpdatedAt(Evaluation $evaluation): \DateTimeImmutable
    {
        return $evaluation->getUpdatedAt() ?? $evaluation->getCreatedAt() ?? new \DateTimeImmutable();
    }

    private function formatParisTimestamp(\DateTimeImmutable $dt): string
    {
        return $dt->setTimezone(new \DateTimeZone(self::PARIS_TZ))->format(\DateTimeInterface::ATOM);
    }

    private function parseTimestamp(string $raw): ?\DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $errorData
     * @return array{ok: bool, error: string, error_data?: array<string, mixed>}
     */
    private function refuse(
        ?McpApiToken $token,
        string $toolName,
        ?int $studentId,
        ?int $assessmentId,
        ?float $previousValue,
        ?float $newValue,
        ?float $gradeScale,
        ?string $previousStatus,
        ?string $newStatus,
        ?string $source,
        ?string $reason,
        string $error,
        ?array $errorData = null,
    ): array {
        $this->recordGradeAudit(
            token: $token,
            toolName: $toolName,
            studentId: $studentId,
            assessmentId: $assessmentId,
            previousValue: $previousValue,
            newValue: $newValue,
            gradeScale: $gradeScale,
            previousStatus: $previousStatus,
            newStatus: $newStatus,
            source: $source,
            reason: $reason,
            result: McpGradeAuditLog::RESULT_REFUSED,
            refusalReason: $error,
        );

        $response = [
            'ok' => false,
            'error' => $error,
        ];
        if ($errorData !== null) {
            $response['error_data'] = $errorData;
        }

        return $response;
    }

    private function recordGradeAudit(
        ?McpApiToken $token,
        string $toolName,
        ?int $studentId,
        ?int $assessmentId,
        ?float $previousValue,
        ?float $newValue,
        ?float $gradeScale,
        ?string $previousStatus,
        ?string $newStatus,
        ?string $source,
        ?string $reason,
        string $result,
        ?string $refusalReason,
    ): void {
        $log = new McpGradeAuditLog(
            token: $token,
            tokenName: $token?->getName() ?? 'Inconnu',
            toolName: $toolName,
            studentId: $studentId,
            assessmentId: $assessmentId,
            previousValue: $previousValue,
            newValue: $newValue,
            gradeScale: $gradeScale,
            previousStatus: $previousStatus,
            newStatus: $newStatus,
            source: $source,
            reason: $reason,
            result: $result,
            refusalReason: $refusalReason,
        );

        $this->em->persist($log);
        $this->em->flush();
    }
}
