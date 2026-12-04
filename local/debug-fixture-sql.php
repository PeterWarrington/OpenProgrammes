<?php
/**
 * Run the example-catalogue seed with SQL logging, to see a failing insert.
 *
 * `bin/console app:seed:catalogue` reports the exception message, which for a
 * constraint violation names the column but not the row. This runs the same
 * command with Doctrine's DebugStack attached and prints the last few
 * statements with their bound parameters on failure - the quickest way to find
 * a pid with a vowel in it, a hyphen in a nid, or a flush ordered the wrong
 * way round.
 *
 *   docker-compose exec -u www-data php php local/debug-fixture-sql.php
 *
 * It PURGES first, exactly as the command does. See "Seed data" in
 * local/README.md.
 */
declare(strict_types = 1);

use App\Kernel;
use Doctrine\DBAL\Logging\DebugStack;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;

require __DIR__ . '/../vendor/autoload.php';

$env = getenv('APP_ENV') ?: 'prod';
$kernel = new Kernel($env, $env !== 'prod');
$kernel->boot();

$em = $kernel->getContainer()->get('doctrine')->getManager();
$stack = new DebugStack();
$em->getConnection()->getConfiguration()->setSQLLogger($stack);

$application = new Application($kernel);
$application->setAutoExit(false);

$status = $application->run(
    new ArrayInput(['command' => 'app:seed:catalogue', '--force' => true]),
    new ConsoleOutput()
);

if ($status !== 0) {
    echo "\n--- the last three statements before it gave up ---\n";
    foreach (array_slice($stack->queries, -3, 3, true) as $i => $query) {
        echo "[$i] " . $query['sql'] . "\n   params: " . json_encode($query['params']) . "\n";
    }
}

exit($status);
