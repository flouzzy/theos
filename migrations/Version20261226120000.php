<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create mcp_api_token and mcp_audit_log tables for the Academie Le Rocher MCP server';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS mcp_api_token (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(120) NOT NULL, token_prefix VARCHAR(24) NOT NULL, token_hash VARCHAR(64) NOT NULL, role VARCHAR(64) NOT NULL, is_active TINYINT(1) NOT NULL, created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', last_used_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', revoked_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX uniq_mcp_api_token_hash (token_hash), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE IF NOT EXISTS mcp_audit_log (id INT AUTO_INCREMENT NOT NULL, token_id INT DEFAULT NULL, token_name VARCHAR(120) NOT NULL, method VARCHAR(80) NOT NULL, tool_name VARCHAR(80) DEFAULT NULL, arguments_json LONGTEXT DEFAULT NULL, status VARCHAR(20) NOT NULL, error_message LONGTEXT DEFAULT NULL, duration_ms INT NOT NULL, client_ip_hash VARCHAR(64) DEFAULT NULL, created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX IDX_MCP_AUDIT_TOKEN (token_id), INDEX idx_mcp_audit_created_at (created_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE mcp_audit_log ADD CONSTRAINT FK_MCP_AUDIT_TOKEN FOREIGN KEY (token_id) REFERENCES mcp_api_token (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mcp_audit_log DROP FOREIGN KEY FK_MCP_AUDIT_TOKEN');
        $this->addSql('DROP TABLE IF EXISTS mcp_audit_log');
        $this->addSql('DROP TABLE IF EXISTS mcp_api_token');
    }
}
