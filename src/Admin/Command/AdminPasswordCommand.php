<?php
declare(strict_types = 1);

namespace App\Admin\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Generate the `admin_password_hash` parameter.
 *
 *     docker-compose exec -u www-data php bin/console admin:password
 *
 * Admin has no default password - an open-source repository with one would be
 * shipping a back door - so /admin is closed until this hash is in
 * config/parameters.yaml. This is the only supported way to produce it,
 * because it is the only one that cannot end with a plaintext password in a
 * config file: the password is asked for on stdin without echo and never
 * written anywhere.
 */
class AdminPasswordCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->setName('admin:password')
            ->setDescription('Hash a password for the admin_password_hash parameter')
            ->addArgument(
                'password',
                InputArgument::OPTIONAL,
                'The password. Omit it to be asked without echo, which is the safer way.'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $password = $input->getArgument('password');
        if (!is_string($password) || $password === '') {
            $question = new Question('Password for the admin account');
            $question->setHidden(true);
            $question->setHiddenFallback(false);
            $password = (string) $io->askQuestion($question);
        }

        if (strlen($password) < 12) {
            $io->warning('That is shorter than 12 characters. It is the only credential on the site.');
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        if (!is_string($hash)) {
            $io->error('password_hash() failed.');

            return 1;
        }

        $io->writeln('');
        $io->writeln('Put this in config/parameters.yaml under `parameters:`');
        $io->writeln('');
        // Single-quoted and with YAML's own escaping, because a bcrypt digest
        // contains $ and / and starts with $, all of which a bare scalar or a
        // double-quoted one would mangle.
        $io->writeln("    admin_password_hash: '" . str_replace("'", "''", $hash) . "'");
        $io->writeln('');

        return 0;
    }
}
