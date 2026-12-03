<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203103047 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Overtime carry-over: settings toggle, per-user balance start date and opening balance';
    }

    // DDL implicitly commits on MySQL/MariaDB; opt out to avoid Doctrine's deprecation notice.
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE settings ADD overtime_carry_over TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE user ADD balance_start_date DATE DEFAULT NULL, ADD opening_balance_minutes INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user DROP balance_start_date, DROP opening_balance_minutes');
        $this->addSql('ALTER TABLE settings DROP overtime_carry_over');
    }
}
