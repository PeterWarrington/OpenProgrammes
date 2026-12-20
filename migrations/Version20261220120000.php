<?php declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Site-wide settings an editor changes in the admin: the front page's
 * featured item and shelves (/admin/homepage), and the public navigation,
 * branding and footer links (/admin/site).
 *
 *   admin_setting   one row per setting: a name and a JSON value
 *
 * ========================= WHY KEY/VALUE ===================================
 *
 * The settings are few, each is read whole, and each has a different shape -
 * a mode and a pid, an ordered list of links, four strings. A column per
 * setting would make every new setting a migration; a row per setting makes
 * it a constant in App\Site\SiteSettings and a section on a page. Nothing
 * queries INSIDE a value, so nothing is lost by it being JSON.
 *
 * ========================= THE DEFAULT IS NO ROW ===========================
 *
 * A setting with no row behaves exactly as the site did before this table
 * existed, and SiteSettings treats a missing TABLE the same way - so a
 * deployment that has not run this migration, and the test database (which
 * Doctrine's schema tool builds without it), still render every page.
 */
final class Version20261220120000 extends AbstractMigration
{
    public function up(Schema $schema) : void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on \'mysql\'.');

        $this->addSql('CREATE TABLE admin_setting ('
            . 'name VARCHAR(64) NOT NULL, '
            . 'value LONGTEXT NOT NULL, '
            . 'updated_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime)\', '
            . 'PRIMARY KEY(name)'
            . ') DEFAULT CHARACTER SET UTF8 COLLATE `UTF8_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema) : void
    {
        $this->abortIf($this->connection->getDatabasePlatform()->getName() !== 'mysql', 'Migration can only be executed safely on \'mysql\'.');

        $this->addSql('DROP TABLE admin_setting');
    }
}
