<?php
declare(strict_types = 1);

namespace App\Admin\Pid;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Pids: the catalogue's public identifiers, and the one piece of data nobody
 * should ever be asked to type.
 *
 * A pid is at least eight lower-case alphanumerics WITH NO VOWELS. The rule is
 * not decorative: it is baked into every route in config/routes.yaml as the
 * requirement `[0-9b-df-hj-np-tv-z]{8,15}`, which is the digits plus b-d, f-h,
 * j-n, p-t and v-z - i.e. the consonants, with a, e, i, o and u excluded so
 * that no identifier can accidentally spell a word. A pid containing a vowel
 * inserts perfectly happily and then 404s on every page that addresses the
 * thing it names, because the router refuses to match it. The failure is at
 * read time, a long way from the mistake.
 *
 * So Admin never asks for one. Every create generates a pid here, checks it
 * against the table it is going into, and retries on the (vanishingly
 * unlikely) collision. Editors can still see the pid and, where it matters,
 * paste in an existing one - validate() is what guards that door.
 *
 * 8 characters out of a 31-symbol alphabet is ~40 bits, which is the same
 * shape as the identifiers already in the catalogue (b00pk64v, p3000010).
 */
class PidGenerator
{
    /** Digits, then the consonants. No a, e, i, o, u - see the class docblock. */
    public const ALPHABET = '0123456789bcdfghjklmnpqrstvwxyz';

    public const LENGTH = 8;

    /** The regex the routes use, anchored. */
    public const PATTERN = '/^[0-9b-df-hj-np-tv-z]{8,15}$/';

    /**
     * Tables Admin writes pid-bearing rows into.
     *
     * An allow-list because the table name is interpolated into the
     * uniqueness query; nothing outside this list can reach the SQL.
     */
    private const TABLES = [
        'core_entity',
        'version',
        'broadcast',
        'image',
        'promotion',
        'contribution',
        'contributor',
        'related_link',
        'segment',
        'segment_event',
        'master_brand',
        'service',
        'membership',
    ];

    /** @var Connection */
    private $connection;

    public function __construct(Connection $connection)
    {
        $this->connection = $connection;
    }

    /**
     * A fresh pid, unique in $table.
     *
     * @throws RuntimeException if a unique pid cannot be found, which would
     *                          mean the generator or the table is broken
     *                          rather than that we were unlucky.
     */
    public function generate(string $table): string
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException(sprintf('Not a pid-bearing table: "%s".', $table));
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $pid = $this->random();
            if (!$this->exists($table, $pid)) {
                return $pid;
            }
        }

        throw new RuntimeException(sprintf('Could not generate an unused pid for "%s".', $table));
    }

    public function exists(string $table, string $pid): bool
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new InvalidArgumentException(sprintf('Not a pid-bearing table: "%s".', $table));
        }

        // $table is from the allow-list above; $pid is bound.
        $found = $this->connection->fetchColumn(
            'SELECT 1 FROM ' . $table . ' WHERE pid = :pid LIMIT 1',
            ['pid' => $pid]
        );

        return $found !== false && $found !== null;
    }

    /**
     * Whether a pid a human supplied is one the router will match.
     */
    public function isValid(string $pid): bool
    {
        return (bool) preg_match(self::PATTERN, $pid);
    }

    /**
     * The message to show someone who typed a bad one. Says what is wrong,
     * not just that something is.
     */
    public function validationMessage(string $pid): ?string
    {
        if ($this->isValid($pid)) {
            return null;
        }

        $length = strlen($pid);
        if ($length < 8 || $length > 15) {
            return 'A pid is between 8 and 15 characters long; this one is ' . $length . '.';
        }

        $offending = preg_replace('/[^aeiouAEIOU]/', '', $pid);
        if ($offending !== '') {
            return 'A pid cannot contain a vowel, and this one contains "'
                . implode('", "', array_unique(str_split(strtolower($offending)))) . '".';
        }

        return 'A pid can only contain digits and lower-case consonants.';
    }

    private function random(): string
    {
        $alphabet = self::ALPHABET;
        $max = strlen($alphabet) - 1;
        $pid = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $pid .= $alphabet[random_int(0, $max)];
        }

        return $pid;
    }
}
