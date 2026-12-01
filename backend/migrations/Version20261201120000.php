<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Agrega la fecha de nacimiento / cumpleaños del cliente (birth_date), opcional.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Agrega birth_date (fecha de nacimiento/cumpleaños) a customers';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE customers ADD COLUMN IF NOT EXISTS birth_date DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE customers DROP COLUMN IF EXISTS birth_date');
    }
}
