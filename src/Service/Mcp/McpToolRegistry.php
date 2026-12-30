<?php

declare(strict_types=1);

namespace App\Service\Mcp;

use App\Entity\McpApiToken;

/**
 * Catalog and dispatcher for the curated MCP tools on academie.lerocher.fr.
 * Extended operator scope: curriculum & cohort creation, updates, publishing, calendar events, pages, cover media,
 * anonymized analytics, and (when authorized by token scope) minimal student grade management.
 * Strictly ZERO direct deletion, ZERO emails/messages/payments/notifications.
 */
final class McpToolRegistry
{
    /** @var list<string> */
    public const GRADE_TOOLS = [
        'list_assessment_results',
        'get_student_grades',
        'list_students_by_cohort',
        'set_student_grade',
        'set_grade_status',
    ];

    public function __construct(
        private readonly McpReadToolHandler $readHandler,
        private readonly McpCurriculumToolHandler $curriculumHandler,
        private readonly McpOperationsToolHandler $operationsHandler,
        private readonly McpMediaToolHandler $mediaHandler,
        private readonly McpGradeToolHandler $gradeHandler,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listTools(?McpApiToken $token = null): array
    {
        $tools = [
            [
                'name' => 'get_academy_overview',
                'description' => 'Get anonymized academy statistics (courses, modules, lessons, quizzes, cohorts, upcoming events, and completion counts). Zero student PII.',
                'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass()],
            ],
            [
                'name' => 'list_courses',
                'description' => 'List courses with optional status and visibility filters.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::COURSE_STATUSES],
                        'visibility' => ['type' => 'string', 'enum' => ['public', 'restricted']],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30],
                    ],
                ],
            ],
            [
                'name' => 'get_course',
                'description' => 'Get full details of a course including ordered modules, lessons summary, and linked cohorts.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'slug' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                    ],
                ],
            ],
            [
                'name' => 'create_course',
                'description' => 'Create a new course (defaults to draft status).',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::COURSE_STATUSES, 'default' => 'draft'],
                        'visibility' => ['type' => 'string', 'enum' => ['public', 'restricted'], 'default' => 'public'],
                        'item_order' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'name' => 'update_course',
                'description' => 'Update an existing course metadata, visibility, order, or status.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::COURSE_STATUSES],
                        'visibility' => ['type' => 'string', 'enum' => ['public', 'restricted']],
                        'item_order' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'name' => 'set_course_status',
                'description' => 'Publish, unpublish (draft), mark private, or archive a course.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id', 'status'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::COURSE_STATUSES],
                    ],
                ],
            ],
            [
                'name' => 'list_modules',
                'description' => 'List modules with optional course_id or status filter.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'course_id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::MODULE_STATUSES],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 40],
                    ],
                ],
            ],
            [
                'name' => 'get_module',
                'description' => 'Get full details of a module including ordered lessons and quizzes.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            [
                'name' => 'create_module',
                'description' => 'Create a new module and optionally attach it to a course.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'course_id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::MODULE_STATUSES, 'default' => 'draft'],
                        'item_order' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'name' => 'update_module',
                'description' => 'Update an existing module or attach it to a course.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'course_id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::MODULE_STATUSES],
                        'item_order' => ['type' => 'integer'],
                    ],
                ],
            ],
            [
                'name' => 'set_module_status',
                'description' => 'Publish, unpublish (draft), mark private, or archive a module.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id', 'status'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::MODULE_STATUSES],
                    ],
                ],
            ],
            [
                'name' => 'list_lessons',
                'description' => 'List lessons with optional module_id or status filter.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'module_id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::LESSON_STATUSES],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 40],
                    ],
                ],
            ],
            [
                'name' => 'get_lesson',
                'description' => 'Get full content, video, transcript, and quizzes of a single lesson.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            [
                'name' => 'create_lesson',
                'description' => 'Create a new lesson inside a module.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['module_id', 'title'],
                    'properties' => [
                        'module_id' => ['type' => 'integer', 'minimum' => 1],
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'content' => ['type' => 'string'],
                        'video_url' => ['type' => 'string', 'maxLength' => 255],
                        'duration' => ['type' => 'integer', 'minimum' => 0],
                        'item_order' => ['type' => 'integer'],
                        'transcript' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::LESSON_STATUSES, 'default' => 'draft'],
                    ],
                ],
            ],
            [
                'name' => 'update_lesson',
                'description' => 'Update an existing lesson content, metadata, video URL, transcript, or status.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'content' => ['type' => 'string'],
                        'video_url' => ['type' => 'string', 'maxLength' => 255],
                        'duration' => ['type' => 'integer', 'minimum' => 0],
                        'item_order' => ['type' => 'integer'],
                        'transcript' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::LESSON_STATUSES],
                    ],
                ],
            ],
            [
                'name' => 'set_lesson_status',
                'description' => 'Publish, unpublish (draft), mark private, or archive a lesson.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id', 'status'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => McpCurriculumToolHandler::LESSON_STATUSES],
                    ],
                ],
            ],
            [
                'name' => 'list_quizzes',
                'description' => 'List quizzes (partiels), homework assignments, and complete exams with optional type, status, course_id, module_id, lesson_id, or cohort_id filters.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => ['quiz', 'homework', 'exam']],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'published', 'archived']],
                        'course_id' => ['type' => 'integer', 'minimum' => 1],
                        'module_id' => ['type' => 'integer', 'minimum' => 1],
                        'lesson_id' => ['type' => 'integer', 'minimum' => 1],
                        'cohort_id' => ['type' => 'integer', 'minimum' => 1],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 40],
                    ],
                ],
            ],
            [
                'name' => 'get_quiz',
                'description' => 'Get full details of a quiz (partiel), homework, or exam including all questions, options, fill-in-the-blank answers, explanations, and grading rubrics.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            [
                'name' => 'get_quiz_stats',
                'description' => 'Get anonymized statistics for a quiz/homework/exam (submitted count, pending teacher reviews, average score, pass rate). Zero student PII.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            [
                'name' => 'create_quiz',
                'description' => 'Create a graded quiz (partiel), homework, or complete exam attached to a lesson, module, course, or cohort. Supports QCM (single/multiple), true/false, fill_in_the_blank ({{answer|alt}} syntax), short_text, open_ended, and file_upload.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title', 'questions'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'type' => ['type' => 'string', 'enum' => ['quiz', 'homework', 'exam'], 'default' => 'quiz'],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'published', 'archived'], 'default' => 'published'],
                        'lesson_id' => ['type' => 'integer', 'minimum' => 1],
                        'module_id' => ['type' => 'integer', 'minimum' => 1],
                        'course_id' => ['type' => 'integer', 'minimum' => 1],
                        'cohort_id' => ['type' => 'integer', 'minimum' => 1],
                        'passing_score_percent' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                        'max_attempts' => ['type' => 'integer', 'minimum' => 1],
                        'due_at' => ['type' => 'string', 'description' => 'Optional ISO 8601 deadline'],
                        'is_required_for_completion' => ['type' => 'boolean'],
                        'publish_evaluation' => ['type' => 'boolean', 'default' => true],
                        'evaluation_max_score' => ['type' => 'number', 'minimum' => 1, 'default' => 20],
                        'questions' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'required' => ['text'],
                                'properties' => [
                                    'text' => ['type' => 'string', 'description' => 'For fill_in_the_blank, wrap expected answers in {{answer}} or {{answer|alt}}.'],
                                    'type' => ['type' => 'string', 'enum' => ['single_choice', 'multiple_choice', 'true_false', 'fill_in_the_blank', 'short_text', 'open_ended', 'file_upload'], 'default' => 'single_choice'],
                                    'points' => ['type' => 'number', 'minimum' => 0.5, 'default' => 1],
                                    'explanation' => ['type' => 'string'],
                                    'grading_rubric' => ['type' => 'string'],
                                    'options' => [
                                        'type' => 'array',
                                        'minItems' => 2,
                                        'items' => [
                                            'type' => 'object',
                                            'required' => ['text', 'is_correct'],
                                            'properties' => [
                                                'text' => ['type' => 'string'],
                                                'is_correct' => ['type' => 'boolean'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'update_quiz',
                'description' => 'Update metadata, settings, status, and/or questions of an existing quiz (partiel), homework, or exam.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => ['string', 'null']],
                        'type' => ['type' => 'string', 'enum' => ['quiz', 'homework', 'exam']],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'published', 'archived']],
                        'passing_score_percent' => ['type' => ['integer', 'null']],
                        'max_attempts' => ['type' => ['integer', 'null']],
                        'due_at' => ['type' => ['string', 'null']],
                        'is_required_for_completion' => ['type' => 'boolean'],
                        'publish_evaluation' => ['type' => 'boolean'],
                        'evaluation_max_score' => ['type' => 'number', 'minimum' => 1],
                        'questions' => ['type' => 'array'],
                    ],
                ],
            ],
            [
                'name' => 'set_quiz_status',
                'description' => 'Publish, move to draft, or archive a quiz, homework, or exam.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id', 'status'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => ['draft', 'published', 'archived']],
                    ],
                ],
            ],
            [
                'name' => 'list_cohorts',
                'description' => 'List cohorts with anonymized student counts.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => McpOperationsToolHandler::COHORT_STATUSES],
                        'year' => ['type' => 'integer'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 30],
                    ],
                ],
            ],
            [
                'name' => 'get_cohort',
                'description' => 'Get cohort details, linked courses, calendar, and anonymized student count.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            [
                'name' => 'create_cohort',
                'description' => 'Create a new cohort with optional linked courses and calendar.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'year' => ['type' => 'integer'],
                        'start_at' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'status' => ['type' => 'string', 'enum' => McpOperationsToolHandler::COHORT_STATUSES, 'default' => 'draft'],
                        'calendar_id' => ['type' => 'integer', 'minimum' => 1],
                        'course_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
                    ],
                ],
            ],
            [
                'name' => 'update_cohort',
                'description' => 'Update an existing cohort metadata, status, linked calendar, or courses.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'description' => ['type' => 'string'],
                        'year' => ['type' => 'integer'],
                        'start_at' => ['type' => 'string'],
                        'status' => ['type' => 'string', 'enum' => McpOperationsToolHandler::COHORT_STATUSES],
                        'calendar_id' => ['type' => ['integer', 'null']],
                        'course_ids' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1]],
                    ],
                ],
            ],
            [
                'name' => 'list_calendars',
                'description' => 'List academy calendars and event categories.',
                'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass()],
            ],
            [
                'name' => 'list_events',
                'description' => 'List calendar events with optional calendar_id, cohort_id, and date range filters.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'calendar_id' => ['type' => 'integer', 'minimum' => 1],
                        'cohort_id' => ['type' => 'integer', 'minimum' => 1],
                        'from' => ['type' => 'string', 'description' => 'ISO 8601 start date'],
                        'to' => ['type' => 'string', 'description' => 'ISO 8601 end date'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 40],
                    ],
                ],
            ],
            [
                'name' => 'create_event',
                'description' => 'Create a calendar event for the academy or a specific cohort.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title', 'start_at'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'start_at' => ['type' => 'string', 'description' => 'ISO 8601 datetime'],
                        'end_at' => ['type' => 'string', 'description' => 'ISO 8601 datetime'],
                        'location' => ['type' => 'string', 'maxLength' => 255],
                        'calendar_id' => ['type' => 'integer', 'minimum' => 1],
                        'cohort_id' => ['type' => 'integer', 'minimum' => 1],
                        'category_id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            [
                'name' => 'update_event',
                'description' => 'Update an existing calendar event.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'start_at' => ['type' => 'string'],
                        'end_at' => ['type' => ['string', 'null']],
                        'location' => ['type' => ['string', 'null']],
                        'calendar_id' => ['type' => ['integer', 'null']],
                        'cohort_id' => ['type' => ['integer', 'null']],
                        'category_id' => ['type' => ['integer', 'null']],
                    ],
                ],
            ],
            [
                'name' => 'list_pages',
                'description' => 'List editorial static pages.',
                'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => new \stdClass()],
            ],
            [
                'name' => 'get_page',
                'description' => 'Get full content of a static page by id or slug.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'slug' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                    ],
                ],
            ],
            [
                'name' => 'create_page',
                'description' => 'Create a new editorial static page.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['title', 'content'],
                    'properties' => [
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100],
                        'content' => ['type' => 'string', 'minLength' => 5],
                        'slug' => ['type' => 'string', 'maxLength' => 100],
                    ],
                ],
            ],
            [
                'name' => 'update_page',
                'description' => 'Update an existing static page.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['id'],
                    'properties' => [
                        'id' => ['type' => 'integer', 'minimum' => 1],
                        'title' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100],
                        'content' => ['type' => 'string'],
                        'slug' => ['type' => 'string', 'maxLength' => 100],
                    ],
                ],
            ],
            [
                'name' => 'set_course_cover',
                'description' => 'Upload and attach a cover image (JPEG, PNG, or WebP, max 5 MB) to a course.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['course_id', 'image_base64', 'mime_type'],
                    'properties' => [
                        'course_id' => ['type' => 'integer', 'minimum' => 1],
                        'image_base64' => ['type' => 'string'],
                        'mime_type' => ['type' => 'string', 'enum' => ['image/jpeg', 'image/png', 'image/webp']],
                        'filename' => ['type' => 'string', 'maxLength' => 120],
                    ],
                ],
            ],
            [
                'name' => 'set_cohort_cover',
                'description' => 'Upload and attach a cover image (JPEG, PNG, or WebP, max 5 MB) to a cohort.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['cohort_id', 'image_base64', 'mime_type'],
                    'properties' => [
                        'cohort_id' => ['type' => 'integer', 'minimum' => 1],
                        'image_base64' => ['type' => 'string'],
                        'mime_type' => ['type' => 'string', 'enum' => ['image/jpeg', 'image/png', 'image/webp']],
                        'filename' => ['type' => 'string', 'maxLength' => 120],
                    ],
                ],
            ],
        ];

        if ($token === null || $token->hasGradesAccess()) {
            $tools = array_merge($tools, $this->gradeToolDefinitions());
        }

        return $tools;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gradeToolDefinitions(): array
    {
        return [
            [
                'name' => 'list_assessment_results',
                'description' => 'Get aggregated results for an assessment (grade count, average, min, max, ungraded cohort students count). Zero student PII.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['assessment_id'],
                    'properties' => [
                        'assessment_id' => ['type' => 'integer', 'minimum' => 1],
                        'cohort_id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            [
                'name' => 'get_student_grades',
                'description' => 'Get grades of a single student identified by opaque student_id (minimal identity only, no email, messages, payments, or lesson progress).',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['student_id'],
                    'properties' => [
                        'student_id' => ['type' => 'string', 'minLength' => 4, 'maxLength' => 120],
                        'cohort_id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                ],
            ],
            [
                'name' => 'list_students_by_cohort',
                'description' => 'List students in a cohort with opaque student_id, firstname, and lastname only (for resolving names to student_id without exposing emails or other PII).',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['cohort_id'],
                    'properties' => [
                        'cohort_id' => ['type' => 'integer', 'minimum' => 1],
                        'search' => ['type' => 'string', 'maxLength' => 120],
                    ],
                ],
            ],
            [
                'name' => 'set_student_grade',
                'description' => 'Create or update a student grade for an assessment. Always saved in draft status, requires explicit scale, source, confirm="SET_GRADE", and expected_updated_at when updating.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['student_id', 'assessment_id', 'grade_value', 'grade_scale', 'source', 'confirm'],
                    'properties' => [
                        'student_id' => ['type' => 'string', 'minLength' => 4, 'maxLength' => 120],
                        'assessment_id' => ['type' => 'integer', 'minimum' => 1],
                        'grade_value' => ['type' => 'number', 'minimum' => 0],
                        'grade_scale' => ['type' => 'number', 'exclusiveMinimum' => 0],
                        'source' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 255],
                        'expected_updated_at' => ['type' => 'string', 'maxLength' => 64],
                        'confirm' => ['type' => 'string'],
                    ],
                ],
            ],
            [
                'name' => 'set_grade_status',
                'description' => 'Validate or cancel a student grade (no deletion). Requires expected_updated_at, confirm ("VALIDATE_GRADE" or "CANCEL_GRADE"), and reason when cancelled.',
                'inputSchema' => [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'required' => ['student_id', 'assessment_id', 'status', 'expected_updated_at', 'confirm'],
                    'properties' => [
                        'student_id' => ['type' => 'string', 'minLength' => 4, 'maxLength' => 120],
                        'assessment_id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => ['validated', 'cancelled']],
                        'reason' => ['type' => 'string', 'maxLength' => 1000],
                        'expected_updated_at' => ['type' => 'string', 'maxLength' => 64],
                        'confirm' => ['type' => 'string'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{ok: bool, data?: array<string, mixed>, error?: string, error_data?: array<string, mixed>, audit_diff?: array<string, mixed>}
     */
    public function callTool(string $name, array $arguments, ?McpApiToken $token = null): array
    {
        if (in_array($name, self::GRADE_TOOLS, true)) {
            if ($token === null || !$token->hasGradesAccess()) {
                return [
                    'ok' => false,
                    'error' => 'Accès refusé : cette clé MCP ne dispose pas de l\'autorisation pour la gestion des notes.',
                ];
            }

            return match ($name) {
                'list_assessment_results' => $this->gradeHandler->listAssessmentResults($arguments, $token),
                'get_student_grades' => $this->gradeHandler->getStudentGrades($arguments, $token),
                'list_students_by_cohort' => $this->gradeHandler->listStudentsByCohort($arguments, $token),
                'set_student_grade' => $this->gradeHandler->setStudentGrade($arguments, $token),
                'set_grade_status' => $this->gradeHandler->setGradeStatus($arguments, $token),
            };
        }

        return match ($name) {
            'get_academy_overview' => $this->readHandler->getAcademyOverview(),
            'list_courses' => $this->readHandler->listCourses($arguments),
            'get_course' => $this->readHandler->getCourse($arguments),
            'create_course' => $this->curriculumHandler->createCourse($arguments),
            'update_course' => $this->curriculumHandler->updateCourse($arguments),
            'set_course_status' => $this->curriculumHandler->setCourseStatus($arguments),
            'list_modules' => $this->readHandler->listModules($arguments),
            'get_module' => $this->readHandler->getModule($arguments),
            'create_module' => $this->curriculumHandler->createModule($arguments),
            'update_module' => $this->curriculumHandler->updateModule($arguments),
            'set_module_status' => $this->curriculumHandler->setModuleStatus($arguments),
            'list_lessons' => $this->readHandler->listLessons($arguments),
            'get_lesson' => $this->readHandler->getLesson($arguments),
            'create_lesson' => $this->curriculumHandler->createLesson($arguments),
            'update_lesson' => $this->curriculumHandler->updateLesson($arguments),
            'set_lesson_status' => $this->curriculumHandler->setLessonStatus($arguments),
            'list_quizzes' => $this->readHandler->listQuizzes($arguments),
            'get_quiz' => $this->readHandler->getQuiz($arguments),
            'get_quiz_stats' => $this->readHandler->getQuizStats($arguments),
            'create_quiz' => $this->curriculumHandler->createQuiz($arguments),
            'update_quiz' => $this->curriculumHandler->updateQuiz($arguments),
            'set_quiz_status' => $this->curriculumHandler->setQuizStatus($arguments),
            'list_cohorts' => $this->readHandler->listCohorts($arguments),
            'get_cohort' => $this->readHandler->getCohort($arguments),
            'create_cohort' => $this->operationsHandler->createCohort($arguments),
            'update_cohort' => $this->operationsHandler->updateCohort($arguments),
            'list_calendars' => $this->readHandler->listCalendars(),
            'list_events' => $this->readHandler->listEvents($arguments),
            'create_event' => $this->operationsHandler->createEvent($arguments),
            'update_event' => $this->operationsHandler->updateEvent($arguments),
            'list_pages' => $this->readHandler->listPages(),
            'get_page' => $this->readHandler->getPage($arguments),
            'create_page' => $this->operationsHandler->createPage($arguments),
            'update_page' => $this->operationsHandler->updatePage($arguments),
            'set_course_cover' => $this->mediaHandler->setCourseCover($arguments),
            'set_cohort_cover' => $this->mediaHandler->setCohortCover($arguments),
            default => ['ok' => false, 'error' => sprintf('Outil MCP inconnu : "%s".', $name)],
        };
    }
}
