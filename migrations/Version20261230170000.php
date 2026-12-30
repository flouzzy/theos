<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add assessment link, status, source and cancellation reason to evaluation, and create dedicated mcp_grade_audit_log table';
    }

    public function up(Schema $schema): void
    {
        $evalTable = $schema->getTable('evaluation');

        if (!$evalTable->hasColumn('quiz_id')) {
            $this->addSql('ALTER TABLE evaluation ADD quiz_id INT DEFAULT NULL');
            $this->addSql('ALTER TABLE evaluation ADD CONSTRAINT FK_EVALUATION_QUIZ FOREIGN KEY (quiz_id) REFERENCES quiz (id) ON DELETE SET NULL');
        }
        if (!$evalTable->hasColumn('status')) {
            $this->addSql("ALTER TABLE evaluation ADD status VARCHAR(20) NOT NULL DEFAULT 'validated'");
        }
        if (!$evalTable->hasColumn('source')) {
            $this->addSql('ALTER TABLE evaluation ADD source VARCHAR(255) DEFAULT NULL');
        }
        if (!$evalTable->hasColumn('cancellation_reason')) {
            $this->addSql('ALTER TABLE evaluation ADD cancellation_reason LONGTEXT DEFAULT NULL');
        }
        if (!$evalTable->hasIndex('idx_evaluation_user_quiz')) {
            $this->addSql('CREATE INDEX idx_evaluation_user_quiz ON evaluation (user_id, quiz_id)');
        }
        if (!$evalTable->hasIndex('idx_evaluation_status')) {
            $this->addSql('CREATE INDEX idx_evaluation_status ON evaluation (status)');
        }

        if (!$schema->hasTable('mcp_grade_audit_log')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE mcp_grade_audit_log (
                    id INT AUTO_INCREMENT NOT NULL,
                    token_id INT DEFAULT NULL,
                    token_name VARCHAR(120) NOT NULL,
                    tool_name VARCHAR(80) NOT NULL,
                    student_id INT DEFAULT NULL,
                    assessment_id INT DEFAULT NULL,
                    previous_value DOUBLE PRECISION DEFAULT NULL,
                    new_value DOUBLE PRECISION DEFAULT NULL,
                    grade_scale DOUBLE PRECISION DEFAULT NULL,
                    previous_status VARCHAR(20) DEFAULT NULL,
                    new_status VARCHAR(20) DEFAULT NULL,
                    source VARCHAR(255) DEFAULT NULL,
                    reason LONGTEXT DEFAULT NULL,
                    result VARCHAR(20) NOT NULL,
                    refusal_reason LONGTEXT DEFAULT NULL,
                    created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                    INDEX IDX_MCP_GRADE_AUDIT_TOKEN (token_id),
                    INDEX idx_mcp_grade_audit_created_at (created_at),
                    INDEX idx_mcp_grade_audit_student_assessment (student_id, assessment_id),
                    PRIMARY KEY(id)
                ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
            $this->addSql('ALTER TABLE mcp_grade_audit_log ADD CONSTRAINT FK_MCP_GRADE_AUDIT_TOKEN FOREIGN KEY (token_id) REFERENCES mcp_api_token (id) ON DELETE SET NULL');
        }
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('mcp_grade_audit_log')) {
            $this->addSql('ALTER TABLE mcp_grade_audit_log DROP FOREIGN KEY FK_MCP_GRADE_AUDIT_TOKEN');
            $this->addSql('DROP TABLE mcp_grade_audit_log');
        }

        $evalTable = $schema->getTable('evaluation');
        if ($evalTable->hasIndex('idx_evaluation_status')) {
            $this->addSql('DROP INDEX idx_evaluation_status ON evaluation');
        }
        if ($evalTable->hasIndex('idx_evaluation_user_quiz')) {
            $this->addSql('DROP INDEX idx_evaluation_user_quiz ON evaluation');
        }
        if ($evalTable->hasForeignKey('FK_EVALUATION_QUIZ')) {
            $this->addSql('ALTER TABLE evaluation DROP FOREIGN KEY FK_EVALUATION_QUIZ');
        }
        foreach (['cancellation_reason', 'source', 'status', 'quiz_id'] as $col) {
            if ($evalTable->hasColumn($col)) {
                $this->addSql(sprintf('ALTER TABLE evaluation DROP %s', $col));
            }
        }
    }
}
