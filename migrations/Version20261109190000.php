<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Editorial documents: the articles and profiles that `/programmes/{pid}/
 * articles` and `/programmes/profiles/{key}/{slug}` render, and the content
 * blocks they are built from.
 *
 * ========================= WHY THESE TABLES EXIST =========================
 *
 * Articles and profiles were authored in an external content system (iSite)
 * and fetched over HTTP as XML. There is no such service here, so the two
 * services behind `app.isite.article_service.class` and
 * `app.isite.profile_service.class` were fakes returning empty results - which
 * is why all four editorial routes 404'd. These tables are the local
 * replacement, read by App\ExternalApi\Isite\Service\{Article,Profile}
 * DbService through exactly the same promise/IsiteResult contract the four
 * controllers already consume, so no controller, presenter or template
 * changed.
 *
 * The domain model is unchanged too: App\ExternalApi\Isite\Domain\{Article,
 * Profile,RowGroup,KeyFact} and the 13 ContentBlock classes are what these
 * rows are built back into. The schema below is a direct transcription of
 * those objects, which is why it looks like a block editor's storage - it is
 * one, and it already was one.
 *
 * ========================= THE SHAPE =======================================
 *
 *   admin_document            one article or profile
 *   admin_document_row_group  an article's rows; each row has two columns
 *   admin_document_block      a typed block, with its fields as JSON
 *   admin_key_fact            a profile's "key facts" list
 *
 * An ARTICLE is an ordered list of row groups, each holding a `primary`
 * (main) and a `secondary` (side) column of blocks. A PROFILE has no row
 * groups: its blocks are a flat list, which is why `row_group_id` is
 * nullable. The profile's single "onward journey" block is one more block in
 * the same table, distinguished by `slot = 'onward'` rather than by a column
 * of its own, so that adding or removing it is an ordinary block write.
 *
 * `payload` is JSON because the thirteen block types have thirteen different
 * field sets and nothing queries inside a block. A block that refers to a
 * programme stores its PID in the payload and the entity is hydrated at read
 * time through the pages service (see App\Admin\Editorial\BlockFactory) -
 * never a serialised entity, and never a database id, because a pid is the
 * stable public identifier and an id is not.
 *
 * ========================= IDENTIFIERS =====================================
 *
 * `content_id` is a GUID and is the document's public identity: the `{key}`
 * in a public URL is that GUID in another base
 * (App\Controller\Helpers\IsiteKeyHelper), so the key is DERIVED and is
 * deliberately not stored - a stored copy could disagree with the URL that
 * reaches the controller.
 *
 * `file_id` is the handle a parent/child relationship was expressed through
 * upstream and is what BaseIsiteObject::getFileId() returns. It is kept
 * because the domain objects and ProfileService::setGroupChildrenOn() are
 * built on it; the actual hierarchy here is the ordinary `parent_id` foreign
 * key.
 *
 * `project_space` is the tenant the document belongs to. Both Show
 * controllers refuse (404) a document whose project space differs from its
 * parent programme's `project_space` option, so Admin maintains that
 * invariant when it saves - see App\Admin\Controller\DocumentController.
 *
 * `site_key` carries BaseIsiteObject's `bbcSite`, which is only ever used as
 * an analytics label. It is named for what it is rather than after a
 * broadcaster, because no table or column in this application names one.
 *
 * ========================= DRAFT AND PUBLISHED =============================
 *
 * `state` is `draft` or `published`, and that is the whole publishing
 * workflow, because the read contract already had a flag for it:
 * `IsiteService::getByContentId($guid, $preview)`. A public request passes
 * false and sees published documents only; `?preview=true` passes true and
 * sees drafts as well. No second mechanism was invented.
 */
final class Version20261109190000 extends AbstractMigration
{
    public function up(Schema $schema) : void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on \'mysql\'.');

        $this->addSql('CREATE TABLE admin_document ('
            . 'id INT AUTO_INCREMENT NOT NULL, '
            . 'parent_id INT DEFAULT NULL, '
            . 'type VARCHAR(16) NOT NULL, '
            . 'content_id VARCHAR(36) NOT NULL, '
            . 'file_id VARCHAR(64) NOT NULL, '
            . 'project_space VARCHAR(64) NOT NULL, '
            . 'parent_pid VARCHAR(15) DEFAULT NULL, '
            . 'title VARCHAR(255) NOT NULL, '
            . 'profile_type VARCHAR(16) DEFAULT NULL, '
            . 'short_synopsis TEXT DEFAULT NULL, '
            . 'long_synopsis TEXT DEFAULT NULL, '
            . 'tagline VARCHAR(255) DEFAULT NULL, '
            . 'branding_id VARCHAR(32) NOT NULL, '
            . 'image_pid VARCHAR(15) NOT NULL, '
            . 'portrait_image_pid VARCHAR(15) DEFAULT NULL, '
            . 'group_size INT DEFAULT NULL, '
            . 'site_key VARCHAR(64) DEFAULT NULL, '
            . 'position INT DEFAULT 0 NOT NULL, '
            . 'state VARCHAR(16) NOT NULL, '
            . 'published_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime)\', '
            . 'created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', '
            . 'updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', '
            . 'UNIQUE INDEX admin_document_content_id_unique (content_id), '
            . 'UNIQUE INDEX admin_document_file_id_unique (file_id), '
            . 'INDEX admin_document_parent_idx (parent_id), '
            . 'INDEX admin_document_listing_idx (type, parent_pid, state), '
            . 'INDEX admin_document_order_idx (type, state, position, title), '
            . 'PRIMARY KEY(id)'
            . ') DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE admin_document_row_group ('
            . 'id INT AUTO_INCREMENT NOT NULL, '
            . 'document_id INT NOT NULL, '
            . 'position INT DEFAULT 0 NOT NULL, '
            . 'INDEX admin_row_group_document_idx (document_id, position), '
            . 'PRIMARY KEY(id)'
            . ') DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE admin_document_block ('
            . 'id INT AUTO_INCREMENT NOT NULL, '
            . 'document_id INT NOT NULL, '
            . 'row_group_id INT DEFAULT NULL, '
            . 'slot VARCHAR(16) NOT NULL, '
            . 'position INT DEFAULT 0 NOT NULL, '
            . 'block_type VARCHAR(32) NOT NULL, '
            . 'payload LONGTEXT NOT NULL COMMENT \'(DC2Type:json_array)\', '
            . 'INDEX admin_block_document_idx (document_id, position), '
            . 'INDEX admin_block_row_group_idx (row_group_id, slot, position), '
            . 'PRIMARY KEY(id)'
            . ') DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB');

        $this->addSql('CREATE TABLE admin_key_fact ('
            . 'id INT AUTO_INCREMENT NOT NULL, '
            . 'document_id INT NOT NULL, '
            . 'position INT DEFAULT 0 NOT NULL, '
            . 'title VARCHAR(255) NOT NULL, '
            . 'answer TEXT NOT NULL, '
            . 'url VARCHAR(255) DEFAULT NULL, '
            . 'INDEX admin_key_fact_document_idx (document_id, position), '
            . 'PRIMARY KEY(id)'
            . ') DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB');

        // A profile group's children are its own rows. SET NULL rather than
        // CASCADE: deleting a group should orphan its members, not delete
        // somebody's work.
        $this->addSql('ALTER TABLE admin_document ADD CONSTRAINT FK_admin_document_parent'
            . ' FOREIGN KEY (parent_id) REFERENCES admin_document (id) ON DELETE SET NULL');

        // Rows, blocks and key facts are parts of a document, not records in
        // their own right, so they go with it.
        $this->addSql('ALTER TABLE admin_document_row_group ADD CONSTRAINT FK_admin_row_group_document'
            . ' FOREIGN KEY (document_id) REFERENCES admin_document (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE admin_document_block ADD CONSTRAINT FK_admin_block_document'
            . ' FOREIGN KEY (document_id) REFERENCES admin_document (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE admin_document_block ADD CONSTRAINT FK_admin_block_row_group'
            . ' FOREIGN KEY (row_group_id) REFERENCES admin_document_row_group (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE admin_key_fact ADD CONSTRAINT FK_admin_key_fact_document'
            . ' FOREIGN KEY (document_id) REFERENCES admin_document (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema) : void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on \'mysql\'.');

        $this->addSql('DROP TABLE admin_key_fact');
        $this->addSql('DROP TABLE admin_document_block');
        $this->addSql('DROP TABLE admin_document_row_group');
        $this->addSql('DROP TABLE admin_document');
    }
}
