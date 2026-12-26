<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\Calendar;
use App\Entity\Cohort;
use App\Entity\Course;
use App\Entity\Event;
use App\Entity\EventCategory;
use App\Entity\Page;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Operational MCP tool handlers for cohorts, calendar events, and static editorial pages.
 * Zero direct deletion, zero student PII access.
 */
final class McpOperationsToolHandler
{
    public const COHORT_STATUSES = ['draft', 'coming_soon', 'published', 'private', 'archived'];

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function createCohort(array $args): array
    {
        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'Le titre de la cohorte est obligatoire.'];
        }

        $status = isset($args['status']) ? trim((string) $args['status']) : 'draft';
        if (!in_array($status, self::COHORT_STATUSES, true)) {
            return ['ok' => false, 'error' => 'Statut de cohorte invalide.'];
        }

        $cohort = new Cohort();
        $cohort->setTitle(mb_substr($title, 0, 255));
        $cohort->setDescription(isset($args['description']) ? (string) $args['description'] : null);
        $cohort->setStatus($status);
        $cohort->setYear(isset($args['year']) ? (int) $args['year'] : (int) date('Y'));

        if (isset($args['start_at']) && is_string($args['start_at']) && trim($args['start_at']) !== '') {
            try {
                $cohort->setStartAt(new \DateTimeImmutable(trim($args['start_at'])));
            } catch (\Throwable) {
                return ['ok' => false, 'error' => 'Date start_at invalide (format YYYY-MM-DD attendu).'];
            }
        }

        if (isset($args['calendar_id']) && (int) $args['calendar_id'] > 0) {
            $calendar = $this->em->getRepository(Calendar::class)->find((int) $args['calendar_id']);
            if (!$calendar instanceof Calendar) {
                return ['ok' => false, 'error' => sprintf('Calendrier #%d introuvable.', (int) $args['calendar_id'])];
            }
            $cohort->setCalendar($calendar);
        }

        if (isset($args['course_ids']) && is_array($args['course_ids'])) {
            $err = $this->syncCohortCourses($cohort, $args['course_ids']);
            if ($err !== null) {
                return ['ok' => false, 'error' => $err];
            }
        }

        $this->em->persist($cohort);
        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $cohort->getId(),
                'title' => $cohort->getTitle(),
                'slug' => $cohort->getSlug(),
                'year' => $cohort->getYear(),
                'status' => $cohort->getStatus(),
                'start_at' => $cohort->getStartAt()?->format('Y-m-d'),
                'courses_count' => $cohort->getCourses()->count(),
            ],
            'audit_diff' => ['action' => 'create_cohort', 'status' => $cohort->getStatus()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function updateCohort(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        $cohort = $id > 0 ? $this->em->getRepository(Cohort::class)->find($id) : null;
        if (!$cohort instanceof Cohort) {
            return ['ok' => false, 'error' => sprintf('Cohorte #%d introuvable.', $id)];
        }

        $beforeStatus = $cohort->getStatus();

        if (isset($args['title'])) {
            $title = trim((string) $args['title']);
            if ($title === '') {
                return ['ok' => false, 'error' => 'Le titre ne peut pas être vide.'];
            }
            $cohort->setTitle(mb_substr($title, 0, 255));
        }
        if (array_key_exists('description', $args)) {
            $cohort->setDescription($args['description'] !== null ? (string) $args['description'] : null);
        }
        if (isset($args['year'])) {
            $cohort->setYear((int) $args['year']);
        }
        if (isset($args['status'])) {
            $status = trim((string) $args['status']);
            if (!in_array($status, self::COHORT_STATUSES, true)) {
                return ['ok' => false, 'error' => 'Statut de cohorte invalide.'];
            }
            $cohort->setStatus($status);
        }
        if (array_key_exists('start_at', $args)) {
            if ($args['start_at'] === null || trim((string) $args['start_at']) === '') {
                $cohort->setStartAt(null);
            } else {
                try {
                    $cohort->setStartAt(new \DateTimeImmutable(trim((string) $args['start_at'])));
                } catch (\Throwable) {
                    return ['ok' => false, 'error' => 'Date start_at invalide (format YYYY-MM-DD attendu).'];
                }
            }
        }
        if (array_key_exists('calendar_id', $args)) {
            if ($args['calendar_id'] === null) {
                $cohort->setCalendar(null);
            } else {
                $calendar = $this->em->getRepository(Calendar::class)->find((int) $args['calendar_id']);
                if (!$calendar instanceof Calendar) {
                    return ['ok' => false, 'error' => sprintf('Calendrier #%d introuvable.', (int) $args['calendar_id'])];
                }
                $cohort->setCalendar($calendar);
            }
        }
        if (isset($args['course_ids']) && is_array($args['course_ids'])) {
            $err = $this->syncCohortCourses($cohort, $args['course_ids']);
            if ($err !== null) {
                return ['ok' => false, 'error' => $err];
            }
        }

        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $cohort->getId(),
                'title' => $cohort->getTitle(),
                'slug' => $cohort->getSlug(),
                'year' => $cohort->getYear(),
                'status' => $cohort->getStatus(),
                'start_at' => $cohort->getStartAt()?->format('Y-m-d'),
                'courses_count' => $cohort->getCourses()->count(),
            ],
            'audit_diff' => ['status_before' => $beforeStatus, 'status_after' => $cohort->getStatus()],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function createEvent(array $args): array
    {
        $title = trim((string) ($args['title'] ?? ''));
        if ($title === '') {
            return ['ok' => false, 'error' => 'Le titre de l\'événement est obligatoire.'];
        }

        try {
            $startAt = new \DateTimeImmutable(trim((string) ($args['start_at'] ?? '')));
        } catch (\Throwable) {
            return ['ok' => false, 'error' => 'Date start_at obligatoire et au format ISO 8601.'];
        }

        $endAt = null;
        if (isset($args['end_at']) && is_string($args['end_at']) && trim($args['end_at']) !== '') {
            try {
                $endAt = new \DateTimeImmutable(trim($args['end_at']));
            } catch (\Throwable) {
                return ['ok' => false, 'error' => 'Date end_at invalide (format ISO 8601 attendu).'];
            }
        }

        $event = new Event();
        $event->setTitle(mb_substr($title, 0, 255));
        $event->setStartAt($startAt);
        $event->setEndAt($endAt);
        $event->setLocation(isset($args['location']) ? mb_substr(trim((string) $args['location']), 0, 255) ?: null : null);

        $err = $this->applyEventRelations($event, $args);
        if ($err !== null) {
            return ['ok' => false, 'error' => $err];
        }

        $this->em->persist($event);
        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $event->getId(),
                'title' => $event->getTitle(),
                'start_at' => $event->getStartAt()?->format(\DateTimeInterface::ATOM),
                'end_at' => $event->getEndAt()?->format(\DateTimeInterface::ATOM),
                'location' => $event->getLocation(),
                'calendar_id' => $event->getCalendar()?->getId(),
                'cohort_id' => $event->getCohort()?->getId(),
            ],
            'audit_diff' => ['action' => 'create_event'],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function updateEvent(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        $event = $id > 0 ? $this->em->getRepository(Event::class)->find($id) : null;
        if (!$event instanceof Event) {
            return ['ok' => false, 'error' => sprintf('Événement #%d introuvable.', $id)];
        }

        if (isset($args['title'])) {
            $title = trim((string) $args['title']);
            if ($title === '') {
                return ['ok' => false, 'error' => 'Le titre ne peut pas être vide.'];
            }
            $event->setTitle(mb_substr($title, 0, 255));
        }
        if (isset($args['start_at']) && is_string($args['start_at']) && trim($args['start_at']) !== '') {
            try {
                $event->setStartAt(new \DateTimeImmutable(trim($args['start_at'])));
            } catch (\Throwable) {
                return ['ok' => false, 'error' => 'Date start_at invalide (format ISO 8601 attendu).'];
            }
        }
        if (array_key_exists('end_at', $args)) {
            if ($args['end_at'] === null || trim((string) $args['end_at']) === '') {
                $event->setEndAt(null);
            } else {
                try {
                    $event->setEndAt(new \DateTimeImmutable(trim((string) $args['end_at'])));
                } catch (\Throwable) {
                    return ['ok' => false, 'error' => 'Date end_at invalide (format ISO 8601 attendu).'];
                }
            }
        }
        if (array_key_exists('location', $args)) {
            $val = $args['location'] !== null ? trim((string) $args['location']) : '';
            $event->setLocation($val !== '' ? mb_substr($val, 0, 255) : null);
        }

        $err = $this->applyEventRelations($event, $args);
        if ($err !== null) {
            return ['ok' => false, 'error' => $err];
        }

        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $event->getId(),
                'title' => $event->getTitle(),
                'start_at' => $event->getStartAt()?->format(\DateTimeInterface::ATOM),
                'end_at' => $event->getEndAt()?->format(\DateTimeInterface::ATOM),
                'location' => $event->getLocation(),
                'calendar_id' => $event->getCalendar()?->getId(),
                'cohort_id' => $event->getCohort()?->getId(),
            ],
            'audit_diff' => ['action' => 'update_event'],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function createPage(array $args): array
    {
        $title = trim((string) ($args['title'] ?? ''));
        $content = (string) ($args['content'] ?? '');
        if ($title === '' || trim($content) === '') {
            return ['ok' => false, 'error' => 'title et content sont obligatoires.'];
        }

        $page = new Page();
        $page->setTitle(mb_substr($title, 0, 100));
        $page->setContent($content);
        if (isset($args['slug']) && is_string($args['slug']) && trim($args['slug']) !== '') {
            $page->setSlug(mb_substr(trim($args['slug']), 0, 100));
        }

        $this->em->persist($page);
        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $page->getId(),
                'title' => $page->getTitle(),
                'slug' => $page->getSlug(),
            ],
            'audit_diff' => ['action' => 'create_page'],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, audit_diff?: array<string, mixed>}
     */
    public function updatePage(array $args): array
    {
        $id = (int) ($args['id'] ?? 0);
        $page = $id > 0 ? $this->em->getRepository(Page::class)->find($id) : null;
        if (!$page instanceof Page) {
            return ['ok' => false, 'error' => sprintf('Page #%d introuvable.', $id)];
        }

        if (isset($args['title'])) {
            $title = trim((string) $args['title']);
            if ($title === '') {
                return ['ok' => false, 'error' => 'Le titre ne peut pas être vide.'];
            }
            $page->setTitle(mb_substr($title, 0, 100));
        }
        if (isset($args['content'])) {
            $page->setContent((string) $args['content']);
        }
        if (isset($args['slug']) && is_string($args['slug']) && trim($args['slug']) !== '') {
            $page->setSlug(mb_substr(trim($args['slug']), 0, 100));
        }

        $this->em->flush();

        return [
            'ok' => true,
            'data' => [
                'id' => $page->getId(),
                'title' => $page->getTitle(),
                'slug' => $page->getSlug(),
            ],
            'audit_diff' => ['action' => 'update_page'],
        ];
    }

    /** @param array<int|string, mixed> $courseIds */
    private function syncCohortCourses(Cohort $cohort, array $courseIds): ?string
    {
        $resolved = [];
        foreach ($courseIds as $rawId) {
            $cid = (int) $rawId;
            if ($cid <= 0) {
                continue;
            }
            $course = $this->em->getRepository(Course::class)->find($cid);
            if (!$course instanceof Course) {
                return sprintf('Cours #%d introuvable.', $cid);
            }
            $resolved[$cid] = $course;
        }

        foreach ($cohort->getCourses()->toArray() as $existing) {
            if (!isset($resolved[$existing->getId()])) {
                $cohort->removeCourse($existing);
            }
        }
        foreach ($resolved as $course) {
            $cohort->addCourse($course);
        }

        return null;
    }

    /** @param array<string, mixed> $args */
    private function applyEventRelations(Event $event, array $args): ?string
    {
        if (array_key_exists('calendar_id', $args)) {
            if ($args['calendar_id'] === null) {
                $event->setCalendar(null);
            } else {
                $calendar = $this->em->getRepository(Calendar::class)->find((int) $args['calendar_id']);
                if (!$calendar instanceof Calendar) {
                    return sprintf('Calendrier #%d introuvable.', (int) $args['calendar_id']);
                }
                $event->setCalendar($calendar);
            }
        }

        if (array_key_exists('cohort_id', $args)) {
            if ($args['cohort_id'] === null) {
                $event->setCohort(null);
            } else {
                $cohort = $this->em->getRepository(Cohort::class)->find((int) $args['cohort_id']);
                if (!$cohort instanceof Cohort) {
                    return sprintf('Cohorte #%d introuvable.', (int) $args['cohort_id']);
                }
                $event->setCohort($cohort);
            }
        }

        if (array_key_exists('category_id', $args)) {
            if ($args['category_id'] === null) {
                $event->setType(null);
            } else {
                $category = $this->em->getRepository(EventCategory::class)->find((int) $args['category_id']);
                if (!$category instanceof EventCategory) {
                    return sprintf('Catégorie d\'événement #%d introuvable.', (int) $args['category_id']);
                }
                $event->setType($category);
            }
        }

        return null;
    }
}
