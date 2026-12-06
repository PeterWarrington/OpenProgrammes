<?php
declare(strict_types = 1);

namespace App\Admin\Twig;

use App\Admin\Catalogue\CatalogueQueries;
use App\Admin\Pid\PidGenerator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Twig\TwigTest;

/**
 * Twig additions for Admin.
 *
 * Just one, and it earns its place: `pid is valid_pid`.
 *
 * Admin is the tool you reach for when a catalogue has been imported badly,
 * and the commonest way for a row to be wrong is a pid the routes cannot
 * match - anything with a vowel in it, anything too short. Such a row inserts
 * perfectly happily, and then `path('find_by_pid', {pid: ...})` throws an
 * InvalidParameterException while GENERATING the link. One bad row in a
 * catalogue of thousands took the whole programme list down with a 500, which
 * is the opposite of what an administrative tool is for.
 *
 * So the templates ask first, and show the row with a marker instead of a
 * link. The regex is PidGenerator's, so there is one definition of what a pid
 * is.
 */
class AdminExtension extends AbstractExtension
{
    /** @return TwigTest[] */
    public function getTests(): array
    {
        return [
            new TwigTest('valid_pid', [$this, 'isValidPid']),
        ];
    }

    /** @return TwigFunction[] */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('type_label', [$this, 'typeLabel']),
        ];
    }

    /**
     * What to call a row's type, which is not always its type.
     *
     * See CatalogueQueries::typeLabel(): a podcast is a brand or a series
     * with a flag, and "Brand" is not what the person who pressed "Add a
     * podcast episode" made.
     *
     * @param array<string, mixed> $row
     */
    public function typeLabel(array $row): string
    {
        return CatalogueQueries::typeLabel($row);
    }

    /**
     * @param mixed $pid
     */
    public function isValidPid($pid): bool
    {
        return is_string($pid) && preg_match(PidGenerator::PATTERN, $pid) === 1;
    }
}
