<?php
declare(strict_types = 1);
namespace Tests\App\ArgumentResolver;

use App\ArgumentResolver\IdentifierValueResolver;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;
use BBC\ProgrammesPagesService\Domain\ValueObject\Sid;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;

class IdentifierValueResolverTest extends TestCase
{
    /** @var ArgumentResolver */
    private static $resolver;

    public static function setUpBeforeClass()
    {
        self::$resolver = new ArgumentResolver(null, [new IdentifierValueResolver()]);
    }

    public function testResolvePid()
    {
        $request = Request::create('/');
        $request->attributes->set('pid', 'b0000001');
        $controller = function (Pid $pid) {
        };

        $this->assertEquals(
            [new Pid('b0000001')],
            self::$resolver->getArguments($request, $controller)
        );
    }

    public function testResolveSid()
    {
        $request = Request::create('/');
        $request->attributes->set('sid', 'lantern_tv');
        $controller = function (Sid $sid) {
        };

        $this->assertEquals(
            [new Sid('lantern_tv')],
            self::$resolver->getArguments($request, $controller)
        );
    }
}
