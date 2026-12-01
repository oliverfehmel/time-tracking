<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201110443 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add OAuth tables for MCP clients (clients, grants, access tokens, authorization codes; all hashed) and the API/MCP access settings';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE oauth_client (id INT AUTO_INCREMENT NOT NULL, last_used_at DATETIME DEFAULT NULL, client_id VARCHAR(64) NOT NULL, name VARCHAR(100) NOT NULL, redirect_uris JSON NOT NULL, created_at DATETIME NOT NULL, client_secret_hash VARCHAR(64) DEFAULT NULL, UNIQUE INDEX uniq_oauth_client_client_id (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE oauth_grant (id INT AUTO_INCREMENT NOT NULL, last_used_at DATETIME DEFAULT NULL, refresh_token_generation INT NOT NULL, refresh_token_hash VARCHAR(64) NOT NULL, refresh_token_expires_at DATETIME NOT NULL, previous_refresh_token_hash VARCHAR(64) DEFAULT NULL, previous_refresh_token_valid_until DATETIME DEFAULT NULL, scope VARCHAR(20) NOT NULL, refresh_token_salt VARCHAR(32) NOT NULL, created_at DATETIME NOT NULL, user_id INT NOT NULL, client_id INT NOT NULL, UNIQUE INDEX uniq_oauth_grant_refresh_hash (refresh_token_hash), INDEX idx_oauth_grant_previous_refresh_hash (previous_refresh_token_hash), INDEX IDX_4E068C5DA76ED395 (user_id), INDEX IDX_4E068C5D19EB6921 (client_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE oauth_access_token (id INT AUTO_INCREMENT NOT NULL, token_hash VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, grant_id INT NOT NULL, UNIQUE INDEX uniq_oauth_access_token_hash (token_hash), INDEX IDX_F7FA86A45C0C89F3 (grant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE oauth_authorization_code (id INT AUTO_INCREMENT NOT NULL, used_at DATETIME DEFAULT NULL, code_hash VARCHAR(64) NOT NULL, redirect_uri LONGTEXT NOT NULL, code_challenge VARCHAR(128) NOT NULL, scope VARCHAR(20) NOT NULL, expires_at DATETIME NOT NULL, grant_id INT DEFAULT NULL, client_id INT NOT NULL, user_id INT NOT NULL, UNIQUE INDEX uniq_oauth_code_hash (code_hash), INDEX IDX_793B08175C0C89F3 (grant_id), INDEX IDX_793B081719EB6921 (client_id), INDEX IDX_793B0817A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE oauth_grant ADD CONSTRAINT FK_4E068C5DA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_grant ADD CONSTRAINT FK_4E068C5D19EB6921 FOREIGN KEY (client_id) REFERENCES oauth_client (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_access_token ADD CONSTRAINT FK_F7FA86A45C0C89F3 FOREIGN KEY (grant_id) REFERENCES oauth_grant (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_authorization_code ADD CONSTRAINT FK_793B08175C0C89F3 FOREIGN KEY (grant_id) REFERENCES oauth_grant (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE oauth_authorization_code ADD CONSTRAINT FK_793B081719EB6921 FOREIGN KEY (client_id) REFERENCES oauth_client (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE oauth_authorization_code ADD CONSTRAINT FK_793B0817A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        // Existing installations keep the REST API open for everybody; the MCP server starts switched off.
        $this->addSql('ALTER TABLE settings ADD api_access VARCHAR(10) DEFAULT \'all\' NOT NULL, ADD mcp_access VARCHAR(10) DEFAULT \'disabled\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE oauth_authorization_code DROP FOREIGN KEY FK_793B08175C0C89F3');
        $this->addSql('ALTER TABLE oauth_authorization_code DROP FOREIGN KEY FK_793B081719EB6921');
        $this->addSql('ALTER TABLE oauth_authorization_code DROP FOREIGN KEY FK_793B0817A76ED395');
        $this->addSql('ALTER TABLE oauth_access_token DROP FOREIGN KEY FK_F7FA86A45C0C89F3');
        $this->addSql('ALTER TABLE oauth_grant DROP FOREIGN KEY FK_4E068C5DA76ED395');
        $this->addSql('ALTER TABLE oauth_grant DROP FOREIGN KEY FK_4E068C5D19EB6921');
        $this->addSql('DROP TABLE oauth_authorization_code');
        $this->addSql('DROP TABLE oauth_access_token');
        $this->addSql('DROP TABLE oauth_grant');
        $this->addSql('DROP TABLE oauth_client');
        $this->addSql('ALTER TABLE settings DROP api_access, DROP mcp_access');
    }
}
