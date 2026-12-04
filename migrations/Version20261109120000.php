<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The `media` table: uploaded audio, video and image files.
 *
 * The only app-owned table in ProgrammesDB. Everything else is mapped from the
 * pinned vendor package and cannot be extended, so this is a new table rather
 * than columns on `version` - see App\Media\Entity\Media for the shape and why
 * audio/video hangs off a Version.
 *
 * It holds the files. The flags that make a programme *findable* as streamable
 * or downloadable stay where the vendor read queries already look for them
 * (core_entity.streamable / streamable_from / streamable_until /
 * streamable_version_id / downloadable_version_id / media_type / duration,
 * version.streamable / downloadable / downloadable_media_sets), and
 * App\Media\MediaUploader maintains both together. Nothing here replaces them,
 * so PodcastsService, VersionsService and ProgrammesAggregationService keep
 * working untouched.
 */
final class Version20261109120000 extends AbstractMigration
{
    public function up(Schema $schema) : void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on \'mysql\'.');

        $this->addSql('CREATE TABLE media ('
            . 'id INT AUTO_INCREMENT NOT NULL, '
            . 'version_id INT DEFAULT NULL, '
            . 'kind VARCHAR(16) NOT NULL, '
            . 'path VARCHAR(255) NOT NULL, '
            . 'mime_type VARCHAR(127) NOT NULL, '
            . 'byte_size BIGINT NOT NULL, '
            . 'duration INT DEFAULT NULL, '
            . 'original_filename VARCHAR(255) NOT NULL, '
            . 'image_filename VARCHAR(80) DEFAULT NULL, '
            . 'is_downloadable TINYINT(1) DEFAULT \'0\' NOT NULL, '
            . 'created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', '
            . 'updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', '
            . 'INDEX media_version_idx (version_id), '
            . 'INDEX media_kind_idx (kind), '
            . 'INDEX media_path_idx (path), '
            . 'UNIQUE INDEX media_image_filename_unique (image_filename), '
            . 'PRIMARY KEY(id)'
            . ') DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB');

        // Deleting a version takes its media rows with it. The files
        // themselves are content-addressed in the store and are collected by
        // App\Media\MediaUploader::remove(), not by the database.
        $this->addSql('ALTER TABLE media ADD CONSTRAINT FK_6A2CA10C4BBC2705 FOREIGN KEY (version_id) REFERENCES version (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema) : void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on \'mysql\'.');

        $this->addSql('DROP TABLE media');
    }
}
