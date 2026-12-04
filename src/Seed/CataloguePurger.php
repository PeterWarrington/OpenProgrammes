<?php
declare(strict_types = 1);

namespace App\Seed;

use App\Media\Entity\Media;
use App\Media\MediaUploader;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Empty the catalogue, so that a seed produces exactly what it declares.
 *
 * ================================ WHY NOT ORMPurger =======================
 *
 * doctrine/data-fixtures - which is where ORMPurger lives - is a DEV
 * dependency (it arrives with doctrine/doctrine-fixtures-bundle), and the
 * example catalogue is product data that has to be loadable from a
 * `composer install --no-dev` deployment. So this does the same job in thirty
 * lines: take the table names from the mapping metadata, add the handful of
 * app-owned tables the vendor package does not map, and truncate the lot with
 * foreign-key checks off.
 *
 * `migration_versions` is NOT in the list and must never be: it is not a
 * mapped entity, and truncating it would make doctrine think the schema had
 * never been built.
 *
 * ========================== THE FILES GO TOO ==============================
 *
 * Uploaded media is bytes in `var/media` as well as rows in `media`, and
 * truncating the table alone would orphan the files for ever - nothing else
 * knows their names, because the name is the hash of the contents. So every
 * Media row is handed to App\Media\MediaUploader::remove() first, which
 * deletes the bytes when no other row shares them.
 */
class CataloguePurger
{
    /**
     * App-owned tables, in an order that respects their foreign keys (child
     * first). Everything else comes from the ORM metadata.
     */
    private const APP_TABLES = [
        'admin_key_fact',
        'admin_document_block',
        'admin_document_row_group',
        'admin_document',
        'admin_nav_item',
    ];

    /** @var EntityManagerInterface */
    private $entityManager;

    /** @var MediaUploader */
    private $uploader;

    public function __construct(EntityManagerInterface $entityManager, MediaUploader $uploader)
    {
        $this->entityManager = $entityManager;
        $this->uploader = $uploader;
    }

    /**
     * @return int the number of tables emptied
     */
    public function purge(): int
    {
        $this->removeMediaFiles();

        $connection = $this->entityManager->getConnection();
        $tables = $this->tables();

        $connection->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $connection->exec('TRUNCATE TABLE ' . $connection->quoteIdentifier($table));
            }
        } finally {
            $connection->exec('SET FOREIGN_KEY_CHECKS = 1');
        }

        $this->entityManager->clear();

        return count($tables);
    }

    /**
     * Delete the bytes behind every stored file, through the uploader, so
     * that nothing is left in var/media that no row names.
     */
    private function removeMediaFiles(): void
    {
        $repository = $this->entityManager->getRepository(Media::class);
        foreach ($repository->findAll() as $media) {
            $this->uploader->remove($media, false);
        }
        $this->entityManager->flush();
    }

    /**
     * @return string[]
     */
    private function tables(): array
    {
        $tables = [];
        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass) {
                continue;
            }
            $tables[$metadata->getTableName()] = true;
            // Many-to-many join tables have no entity of their own.
            foreach ($metadata->associationMappings as $mapping) {
                if (isset($mapping['joinTable']['name'])) {
                    $tables[$mapping['joinTable']['name']] = true;
                }
            }
        }

        foreach (self::APP_TABLES as $table) {
            $tables[$table] = true;
        }

        unset($tables['migration_versions']);

        return array_keys($tables);
    }
}
