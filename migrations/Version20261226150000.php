<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Extend quiz and quiz_question for native Quiz/Homework/Exam engine and create quiz_attempt & quiz_answer tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE quiz ADD description LONGTEXT DEFAULT NULL, ADD type VARCHAR(20) DEFAULT \'quiz\' NOT NULL, ADD status VARCHAR(20) DEFAULT \'published\' NOT NULL, ADD course_id INT DEFAULT NULL, ADD cohort_id INT DEFAULT NULL, ADD passing_score_percent SMALLINT DEFAULT 60, ADD max_attempts SMALLINT DEFAULT NULL, ADD due_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', ADD is_required_for_completion TINYINT(1) DEFAULT 0 NOT NULL, ADD publish_evaluation TINYINT(1) DEFAULT 0 NOT NULL, ADD evaluation_max_score DOUBLE PRECISION DEFAULT 20 NOT NULL');
        $this->addSql('ALTER TABLE quiz ADD CONSTRAINT FK_QUIZ_COURSE FOREIGN KEY (course_id) REFERENCES course (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE quiz ADD CONSTRAINT FK_QUIZ_COHORT FOREIGN KEY (cohort_id) REFERENCES cohort (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_QUIZ_COURSE ON quiz (course_id)');
        $this->addSql('CREATE INDEX IDX_QUIZ_COHORT ON quiz (cohort_id)');

        $this->addSql('ALTER TABLE quiz_question ADD type VARCHAR(30) DEFAULT \'single_choice\' NOT NULL, ADD points DOUBLE PRECISION DEFAULT 1 NOT NULL, ADD position SMALLINT DEFAULT 0 NOT NULL, ADD explanation LONGTEXT DEFAULT NULL, ADD grading_rubric LONGTEXT DEFAULT NULL, ADD is_required TINYINT(1) DEFAULT 1 NOT NULL');

        $this->addSql('CREATE TABLE IF NOT EXISTS quiz_attempt (id INT AUTO_INCREMENT NOT NULL, quiz_id INT NOT NULL, user_id INT NOT NULL, cohort_id INT DEFAULT NULL, graded_by_id INT DEFAULT NULL, evaluation_id INT DEFAULT NULL, attempt_number SMALLINT DEFAULT 1 NOT NULL, status VARCHAR(24) DEFAULT \'in_progress\' NOT NULL, auto_score DOUBLE PRECISION DEFAULT 0 NOT NULL, manual_score DOUBLE PRECISION DEFAULT 0 NOT NULL, total_score DOUBLE PRECISION DEFAULT 0 NOT NULL, max_score DOUBLE PRECISION DEFAULT 0 NOT NULL, global_feedback LONGTEXT DEFAULT NULL, started_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', submitted_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', graded_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX idx_quiz_attempt_status (status), INDEX idx_quiz_attempt_user_quiz (user_id, quiz_id), INDEX IDX_QA_QUIZ (quiz_id), INDEX IDX_QA_COHORT (cohort_id), INDEX IDX_QA_GRADER (graded_by_id), UNIQUE INDEX UNIQ_QA_EVALUATION (evaluation_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE quiz_attempt ADD CONSTRAINT FK_QA_QUIZ FOREIGN KEY (quiz_id) REFERENCES quiz (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_attempt ADD CONSTRAINT FK_QA_USER FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_attempt ADD CONSTRAINT FK_QA_COHORT FOREIGN KEY (cohort_id) REFERENCES cohort (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE quiz_attempt ADD CONSTRAINT FK_QA_GRADER FOREIGN KEY (graded_by_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE quiz_attempt ADD CONSTRAINT FK_QA_EVALUATION FOREIGN KEY (evaluation_id) REFERENCES evaluation (id) ON DELETE SET NULL');

        $this->addSql('CREATE TABLE IF NOT EXISTS quiz_answer (id INT AUTO_INCREMENT NOT NULL, attempt_id INT NOT NULL, question_id INT NOT NULL, selected_option_ids JSON DEFAULT NULL, text_answer LONGTEXT DEFAULT NULL, file_path VARCHAR(500) DEFAULT NULL, is_auto_graded TINYINT(1) DEFAULT 0 NOT NULL, is_correct TINYINT(1) DEFAULT NULL, awarded_points DOUBLE PRECISION DEFAULT NULL, max_points DOUBLE PRECISION DEFAULT 1 NOT NULL, teacher_feedback LONGTEXT DEFAULT NULL, INDEX IDX_QANS_ATTEMPT (attempt_id), INDEX IDX_QANS_QUESTION (question_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE quiz_answer ADD CONSTRAINT FK_QANS_ATTEMPT FOREIGN KEY (attempt_id) REFERENCES quiz_attempt (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE quiz_answer ADD CONSTRAINT FK_QANS_QUESTION FOREIGN KEY (question_id) REFERENCES quiz_question (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS quiz_answer');
        $this->addSql('DROP TABLE IF EXISTS quiz_attempt');
        $this->addSql('ALTER TABLE quiz_question DROP type, DROP points, DROP position, DROP explanation, DROP grading_rubric, DROP is_required');
        $this->addSql('ALTER TABLE quiz DROP FOREIGN KEY FK_QUIZ_COURSE, DROP FOREIGN KEY FK_QUIZ_COHORT');
        $this->addSql('DROP INDEX IDX_QUIZ_COURSE ON quiz');
        $this->addSql('DROP INDEX IDX_QUIZ_COHORT ON quiz');
        $this->addSql('ALTER TABLE quiz DROP description, DROP type, DROP status, DROP course_id, DROP cohort_id, DROP passing_score_percent, DROP max_attempts, DROP due_at, DROP is_required_for_completion, DROP publish_evaluation, DROP evaluation_max_score');
    }
}
