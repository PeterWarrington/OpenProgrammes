<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The site navigation, as stored configuration rather than a hard-coded list.
 *
 * ========================= WHY THIS TABLE EXISTS ==========================
 *
 * App\Branding\BrandingPlaceholderResolver::availableSections() decides the
 * per-programme navigation IN CODE: it asks the denormalised counters whether
 * a programme has episodes, clips, pictures, features, profiles or a podcast,
 * and emits an item for each that is non-zero. That is a good default and it
 * stays the default - a navigation that has to be configured before a
 * programme has one is a worse starting point than a navigation that follows
 * the content.
 *
 * What it cannot do is be edited. There is no way to rename "Episodes" to
 * "All episodes" for one programme, to hide a section that has content but is
 * not ready, to reorder them, or to add a link to anywhere else. This table
 * is that, and nothing more:
 *
 *   admin_nav_item   one navigation item, or one OVERRIDE of a built-in one
 *
 * ========================= THE SHAPE =======================================
 *
 * `scope_pid` is the programme the row applies to, or NULL for "every
 * programme". A row with a pid wins over a row without one, so the defaults
 * are set once and a single programme can differ without copying the whole
 * list.
 *
 * `section` names a BUILT-IN section (home, episodes, clips, galleries,
 * features, profiles, podcasts) and makes the row an override of it: the item
 * keeps its own address and its own availability rule, and the row only says
 * where it sits, what it is called and whether it is shown. `section` NULL
 * makes the row a custom item, which needs a `url` of its own.
 *
 * `label` NULL means "whatever the translation says", so a default ordering
 * does not freeze the wording of six items into English.
 *
 * `is_visible` is how a section is hidden. Deleting the row would only
 * restore the default, which is the opposite of what hiding means.
 *
 * ========================= WHAT IT DELIBERATELY IS NOT ====================
 *
 * Not a tree. The masthead navigation is one strip of items and has never had
 * a second level; a parent_id here would be a column nothing could render.
 *
 * Not per-section availability rules. Whether a programme HAS episodes is a
 * fact about the catalogue, not a decision, and it is already answered by the
 * counters the resolver reads. This table can hide a section that exists; it
 * cannot show one that does not, because the link would 404.
 */
final class Version20261201120000 extends AbstractMigration
{
    public function up(Schema $schema) : void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on \'mysql\'.');

        $this->addSql('CREATE TABLE admin_nav_item ('
            . 'id INT AUTO_INCREMENT NOT NULL, '
            . 'scope_pid VARCHAR(15) DEFAULT NULL, '
            . 'section VARCHAR(32) DEFAULT NULL, '
            . 'label VARCHAR(64) DEFAULT NULL, '
            . 'url VARCHAR(255) DEFAULT NULL, '
            . 'position INT DEFAULT 0 NOT NULL, '
            . 'is_visible TINYINT(1) DEFAULT 1 NOT NULL, '
            . 'created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', '
            . 'updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', '
            . 'INDEX admin_nav_scope_idx (scope_pid, position), '
            . 'PRIMARY KEY(id)'
            . ') DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema) : void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on \'mysql\'.');

        $this->addSql('DROP TABLE admin_nav_item');
    }
}
