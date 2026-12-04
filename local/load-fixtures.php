<?php
/**
 * Load the fixtures under tests/DataFixtures/ORM into the running database.
 *
 * The fixtures under tests/DataFixtures/ORM are normally loaded by
 * liip/functional-test-bundle inside the test suite (against SQLite).
 * DoctrineFixturesBundle is only registered for the test environment (see
 * config/bundles.php), so there is no doctrine:fixtures:load command outside
 * it. This does the same job by hand.
 *
 * Usage: php local/load-fixtures.php [FixtureClassName ...]
 *        (defaults to HomeFixture, which pulls in NetworksAndServicesFixture)
 *
 * Runs against APP_ENV, so it writes to whichever database the running stack
 * is configured for.
 */
declare(strict_types = 1);

use App\Kernel;
use Doctrine\Common\DataFixtures\Executor\ORMExecutor;
use Doctrine\Common\DataFixtures\Loader;
use Doctrine\Common\DataFixtures\Purger\ORMPurger;

require __DIR__ . '/../vendor/autoload.php';

$names = array_slice($argv, 1) ?: ['HomeFixture'];

$env = getenv('APP_ENV') ?: 'prod';
$kernel = new Kernel($env, $env !== 'prod');
$kernel->boot();
$em = $kernel->getContainer()->get('doctrine')->getManager();

$loader = new Loader();
foreach ($names as $name) {
    $class = 'Tests\\App\\DataFixtures\\ORM\\' . $name;
    if (!class_exists($class)) {
        fwrite(STDERR, "No such fixture: $class\n");
        exit(1);
    }
    $loader->addFixture(new $class());
    echo "queued  $name\n";
}

// addFixture() pulls in DependentFixtureInterface dependencies itself.
$fixtures = $loader->getFixtures();
echo "loading " . count($fixtures) . " fixture(s) (incl. dependencies)...\n";

(new ORMExecutor($em, new ORMPurger()))->execute($fixtures);

echo "done\n";
