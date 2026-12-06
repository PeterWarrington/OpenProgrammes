<?php
declare(strict_types = 1);

namespace App\Export\Command;

use App\Export\StaticExporter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * bin/console app:export:static
 *
 * Write the public site to a directory of files, for GitHub Pages or any
 * other host that serves files and nothing else. See App\Export\StaticExporter
 * for what it follows and where things land.
 *
 *   bin/console app:export:static
 *   bin/console app:export:static --out=var/export --base=/my-repo
 *   bin/console app:export:static --no-media        (pages and pictures only)
 *
 * On GitHub Pages:
 *
 *   * a USER site at <you>.github.io needs no --base;
 *   * a PROJECT site at <you>.github.io/<repo> needs --base=/<repo>, because
 *     every address this application writes starts at /.
 *
 * What an export cannot do is the parts of the site that are not files: there
 * is no admin, no search, and a podcast feed is a snapshot from the moment it
 * was written. Export again after publishing; it is the publishing system
 * that stays at home.
 */
class ExportStaticCommand extends Command
{
    protected static $defaultName = 'app:export:static';

    /** @var StaticExporter */
    private $exporter;

    /** @var string */
    private $projectDir;

    public function __construct(StaticExporter $exporter, string $projectDir)
    {
        parent::__construct();
        $this->exporter = $exporter;
        $this->projectDir = rtrim($projectDir, '/');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Write the public site to a directory of static files (for GitHub Pages and the like)')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'Where to write it', 'var/export')
            ->addOption(
                'base',
                null,
                InputOption::VALUE_REQUIRED,
                'A subpath the site will live under, e.g. /my-repo for a GitHub project site',
                ''
            )
            ->addOption('no-media', null, InputOption::VALUE_NONE, 'Skip the audio and video files');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Exporting the public site');

        $out = (string) $input->getOption('out');
        if (strpos($out, '/') !== 0) {
            $out = $this->projectDir . '/' . $out;
        }
        $base = (string) $input->getOption('base');
        $withMedia = !$input->getOption('no-media');

        $io->text('Into ' . $out . ($base === '' ? '' : ', under ' . $base));
        $io->newLine();

        $report = $this->exporter->export($out, $base, $withMedia, function (string $path, int $status) use ($io) {
            $io->writeln(sprintf(' %s  %s', $status === 200 ? '  ' : (string) $status, $path));
        });

        $io->newLine();
        $io->table(['', 'written'], [
            ['pages', $report['pages']],
            ['assets', $report['assets']],
            ['pictures', $report['images']],
            ['media files', $withMedia ? $report['media'] : 'skipped'],
        ]);

        if ($report['failed']) {
            $io->warning('Some addresses did not answer with a page, and are not in the export:');
            foreach ($report['failed'] as $path => $status) {
                $io->writeln(sprintf('   %s  %s', $status, $path));
            }
        }

        $io->success('Exported.');
        $io->text([
            'Try it with any static server, from the directory above:',
            '    python3 -m http.server 8001',
            '',
            'For GitHub Pages, commit the directory to a repository (or push it to a',
            'gh-pages branch) and turn Pages on. A project site lives under a subpath,',
            'so export it again with --base=/<repo> if you did not.',
        ]);

        return 0;
    }
}
