<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Settings: which year\'s quota an absence spanning New Year is charged to';
    }

    // DDL implicitly commits on MySQL/MariaDB; opt out to avoid Doctrine's deprecation notice.
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE settings ADD cross_year_quota VARCHAR(10) DEFAULT \'per_day\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE settings DROP cross_year_quota');
    }
}
