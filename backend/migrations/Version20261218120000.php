<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Control del trámite de tarjeta de propiedad/placa por venta de moto (S/ 200,
 * se cobra aparte del comprobante). Se guarda si la venta lo requiere (tiene moto),
 * si ya se pagó y en qué fecha.
 */
final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Agrega control de tarjeta de propiedad (tarjeta_applies, tarjeta_paid, tarjeta_paid_at) a sales';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE sales ADD COLUMN IF NOT EXISTS tarjeta_applies BOOLEAN DEFAULT false NOT NULL");
        $this->addSql("ALTER TABLE sales ADD COLUMN IF NOT EXISTS tarjeta_paid BOOLEAN DEFAULT false NOT NULL");
        $this->addSql("ALTER TABLE sales ADD COLUMN IF NOT EXISTS tarjeta_paid_at DATE DEFAULT NULL");
        // Marca como "aplica" las ventas de moto ya existentes (tienen una unidad en sus ítems).
        $this->addSql("UPDATE sales s SET tarjeta_applies = true WHERE EXISTS (SELECT 1 FROM sale_items si WHERE si.sale_id = s.id AND si.item_type = 'MOTORCYCLE_UNIT')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sales DROP COLUMN IF EXISTS tarjeta_applies');
        $this->addSql('ALTER TABLE sales DROP COLUMN IF EXISTS tarjeta_paid');
        $this->addSql('ALTER TABLE sales DROP COLUMN IF EXISTS tarjeta_paid_at');
    }
}
