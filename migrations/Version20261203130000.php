<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Courses: empreinte du fichier tel qu\'il a ete envoye, pour reconnaitre un fichier envoye deux fois.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE course_attachment ADD COLUMN original_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_course_attachment_original_hash ON course_attachment (user_id, original_hash)');
        // Un fichier qui n'est pas une image est garde tel qu'il a ete envoye: son empreinte est celle de
        // l'envoi. Une image a ete remplacee par sa version legere: l'empreinte de l'envoi n'est plus connue.
        $this->addSql("UPDATE course_attachment SET original_hash = content_hash WHERE mime_type NOT LIKE 'image/%' AND content_hash <> ''");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_course_attachment_original_hash');
        $this->addSql('ALTER TABLE course_attachment DROP COLUMN original_hash');
    }
}
