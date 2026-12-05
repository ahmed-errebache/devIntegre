<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261205071908 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE registration DROP CONSTRAINT fk_62a8a7a79d1c3019');
        $this->addSql('ALTER TABLE registration ADD created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL');
        $this->addSql('ALTER TABLE registration ADD status VARCHAR(30) NOT NULL');
        $this->addSql('ALTER TABLE registration ADD event_id INT NOT NULL');
        $this->addSql('ALTER TABLE registration ADD CONSTRAINT FK_62A8A7A79D1C3019 FOREIGN KEY (participant_id) REFERENCES "user" (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE registration ADD CONSTRAINT FK_62A8A7A771F7E88B FOREIGN KEY (event_id) REFERENCES event (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('CREATE UNIQUE INDEX uniq_participant_event ON registration (participant_id, event_id)');
        $this->addSql('CREATE INDEX IDX_62A8A7A771F7E88B ON registration (event_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE registration DROP CONSTRAINT FK_62A8A7A79D1C3019');
        $this->addSql('ALTER TABLE registration DROP CONSTRAINT FK_62A8A7A771F7E88B');
        $this->addSql('DROP INDEX uniq_participant_event');
        $this->addSql('DROP INDEX IDX_62A8A7A771F7E88B');
        $this->addSql('ALTER TABLE registration DROP created_at');
        $this->addSql('ALTER TABLE registration DROP status');
        $this->addSql('ALTER TABLE registration DROP event_id');
        $this->addSql('ALTER TABLE registration ADD CONSTRAINT fk_62a8a7a79d1c3019 FOREIGN KEY (participant_id) REFERENCES "user" (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
    }
}
