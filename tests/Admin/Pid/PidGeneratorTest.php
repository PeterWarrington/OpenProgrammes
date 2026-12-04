<?php
declare(strict_types = 1);

namespace Tests\App\Admin\Pid;

use App\Admin\Pid\PidGenerator;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Pids are the one piece of data an editor must never be asked to type.
 *
 * The rule - eight or more lower-case alphanumerics with NO VOWELS - is not
 * decorative: it is the requirement on every route in config/routes.yaml. A
 * pid with a vowel in it inserts perfectly happily and then cannot have a URL
 * generated for it at all, so the failure turns up much later and a long way
 * from the mistake. (It happened during this wave: a test fixture used
 * `epsd0001` and took the admin programme list down with a 500.)
 */
class PidGeneratorTest extends TestCase
{
    /** The requirement copied from config/routes.yaml, not from the class under test. */
    private const ROUTE_REQUIREMENT = '/^[0-9b-df-hj-np-tv-z]{8,15}$/';

    public function testAGeneratedPidMatchesTheRequirementOnEveryRoute(): void
    {
        $generator = new PidGenerator($this->connectionReturning(false));

        // Enough to be confident about the alphabet rather than lucky about
        // one draw.
        for ($i = 0; $i < 500; $i++) {
            $pid = $generator->generate('core_entity');

            $this->assertRegExp(self::ROUTE_REQUIREMENT, $pid);
            $this->assertSame(8, strlen($pid));
            $this->assertSame(
                '',
                preg_replace('/[^aeiou]/', '', $pid),
                'A generated pid contained a vowel: ' . $pid
            );
            $this->assertSame(strtolower($pid), $pid);
        }
    }

    public function testGeneratedPidsAreNotAllTheSame(): void
    {
        $generator = new PidGenerator($this->connectionReturning(false));

        $pids = [];
        for ($i = 0; $i < 200; $i++) {
            $pids[] = $generator->generate('core_entity');
        }

        // 31^8 is about 850 billion, so 200 draws colliding would mean the
        // generator is not random.
        $this->assertCount(200, array_unique($pids));
    }

    public function testACollisionIsRetriedRatherThanReturned(): void
    {
        $connection = $this->createMock(Connection::class);
        // Taken twice, then free: the generator must keep going.
        $connection->expects($this->exactly(3))
            ->method('fetchColumn')
            ->willReturnOnConsecutiveCalls(1, 1, false);

        $pid = (new PidGenerator($connection))->generate('core_entity');

        $this->assertRegExp(self::ROUTE_REQUIREMENT, $pid);
    }

    public function testAnEndlessRunOfCollisionsThrowsRatherThanLoopingForever(): void
    {
        $this->expectException(\RuntimeException::class);

        (new PidGenerator($this->connectionReturning(1)))->generate('core_entity');
    }

    /**
     * The table name is interpolated into the uniqueness query, so it comes
     * from an allow-list and nothing else can reach the SQL.
     */
    public function testAnUnknownTableIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PidGenerator($this->connectionReturning(false)))->generate('admin_user; DROP TABLE core_entity');
    }

    /**
     * @dataProvider validPidProvider
     */
    public function testValidPidsAreAccepted(string $pid): void
    {
        $generator = new PidGenerator($this->connectionReturning(false));

        $this->assertTrue($generator->isValid($pid), $pid . ' should be valid');
        $this->assertNull($generator->validationMessage($pid));
    }

    /** @return array<string, string[]> */
    public function validPidProvider(): array
    {
        return [
            // Real ones from the catalogue.
            'b006q2x0' => ['b006q2x0'],
            'p3000010' => ['p3000010'],
            // y is a consonant as far as the route is concerned.
            'y is allowed' => ['016mydmb'],
            'fifteen characters' => ['b006q2x0b006q2x'],
        ];
    }

    public function testAPidWithAVowelIsRejectedAndTheMessageNamesTheVowel(): void
    {
        $generator = new PidGenerator($this->connectionReturning(false));

        $this->assertFalse($generator->isValid('episode1'));
        $message = (string) $generator->validationMessage('episode1');

        $this->assertContains('vowel', $message);
        $this->assertContains('"e"', $message);
        $this->assertContains('"i"', $message);
        $this->assertContains('"o"', $message);
    }

    public function testATooShortPidIsRejectedAndTheMessageGivesTheLength(): void
    {
        $generator = new PidGenerator($this->connectionReturning(false));

        $this->assertFalse($generator->isValid('b006q2'));
        $this->assertSame(
            'A pid is between 8 and 15 characters long; this one is 6.',
            $generator->validationMessage('b006q2')
        );
    }

    public function testATooLongPidIsRejected(): void
    {
        $generator = new PidGenerator($this->connectionReturning(false));

        $this->assertFalse($generator->isValid('b006q2x0b006q2x0'));
        $this->assertContains('16', (string) $generator->validationMessage('b006q2x0b006q2x0'));
    }

    public function testAPidWithPunctuationIsRejected(): void
    {
        $generator = new PidGenerator($this->connectionReturning(false));

        $this->assertFalse($generator->isValid('b006-2x0'));
        $this->assertContains(
            'digits and lower-case consonants',
            (string) $generator->validationMessage('b006-2x0')
        );
    }

    public function testAnUppercasePidIsRejected(): void
    {
        $generator = new PidGenerator($this->connectionReturning(false));

        $this->assertFalse($generator->isValid('B006Q2X0'));
    }

    public function testExistsAsksTheRightTable(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('fetchColumn')
            ->with(
                $this->stringContains('FROM version WHERE pid = :pid'),
                ['pid' => 'vrsn0001']
            )
            ->willReturn(1);

        $this->assertTrue((new PidGenerator($connection))->exists('version', 'vrsn0001'));
    }

    /**
     * @param mixed $value
     * @return Connection
     */
    private function connectionReturning($value)
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchColumn')->willReturn($value);

        return $connection;
    }
}
