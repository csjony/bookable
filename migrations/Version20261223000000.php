<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Floor plans, amenities, people, check-in, no-show release, repeating bookings; one room and one desk per person at a time';
    }

    public function up(Schema $schema): void
    {
        // Where each space sits on its floor plan, and what a room offers.
        $this->addSql('ALTER TABLE spaces ADD floor INT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE spaces ADD map_x INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE spaces ADD map_y INT DEFAULT 0 NOT NULL');
        $this->addSql("ALTER TABLE spaces ADD area VARCHAR(60) DEFAULT '' NOT NULL");
        $this->addSql("ALTER TABLE spaces ADD amenities JSON DEFAULT '[]' NOT NULL");
        foreach (['floor', 'map_x', 'map_y', 'area', 'amenities'] as $column) {
            $this->addSql("ALTER TABLE spaces ALTER $column DROP DEFAULT");
        }

        // The kind of space is copied onto each booking so the database can say
        // "one room and one desk per person at a time" in a single constraint.
        $this->addSql('ALTER TABLE bookings ADD kind VARCHAR(10) DEFAULT NULL');
        $this->addSql('UPDATE bookings b SET kind = s.kind FROM spaces s WHERE s.id = b.space_id');
        $this->addSql('ALTER TABLE bookings ALTER kind SET NOT NULL');
        $this->addSql('ALTER TABLE bookings ADD checked_in_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE bookings ADD released_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE bookings ADD series_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('CREATE INDEX bookings_series ON bookings (series_id)');
        $this->addSql('ALTER TABLE bookings DROP CONSTRAINT IF EXISTS bookings_status_check');
        $this->addSql("ALTER TABLE bookings ADD CONSTRAINT bookings_status_check CHECK (status IN ('confirmed', 'cancelled', 'released'))");

        $this->addSql('ALTER TABLE bookings DROP CONSTRAINT bookings_owner_no_overlap');
        $this->addSql(<<<'SQL'
            ALTER TABLE bookings ADD CONSTRAINT bookings_owner_no_overlap
                EXCLUDE USING gist (owner_email WITH =, kind WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
                WHERE (status = 'confirmed')
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE people (
                email VARCHAR(180) NOT NULL,
                name VARCHAR(80) NOT NULL,
                team VARCHAR(60) NOT NULL,
                PRIMARY KEY (email)
            )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE people');
        $this->addSql('ALTER TABLE bookings DROP CONSTRAINT bookings_owner_no_overlap');
        $this->addSql("UPDATE bookings SET status = 'cancelled' WHERE status = 'released'");
        $this->addSql(<<<'SQL'
            ALTER TABLE bookings ADD CONSTRAINT bookings_owner_no_overlap
                EXCLUDE USING gist (owner_email WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
                WHERE (status = 'confirmed')
            SQL);
        $this->addSql('ALTER TABLE bookings DROP CONSTRAINT bookings_status_check');
        $this->addSql("ALTER TABLE bookings ADD CONSTRAINT bookings_status_check CHECK (status IN ('confirmed', 'cancelled'))");
        $this->addSql('DROP INDEX bookings_series');
        $this->addSql('ALTER TABLE bookings DROP kind, DROP checked_in_at, DROP released_at, DROP series_id');
        $this->addSql('ALTER TABLE spaces DROP floor, DROP map_x, DROP map_y, DROP area, DROP amenities');
    }
}
