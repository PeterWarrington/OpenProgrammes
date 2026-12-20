<?php
declare(strict_types = 1);

namespace Tests\App\Site;

use App\Site\LinkValidator;
use PHPUnit\Framework\TestCase;

class LinkValidatorTest extends TestCase
{
    /** @dataProvider links */
    public function testLinks(string $url, bool $valid)
    {
        $this->assertSame($valid, LinkValidator::isValid($url));
    }

    public function links(): array
    {
        return [
            'site path' => ['/programmes/b0c93l0q', true],
            'root' => ['/', true],
            'https' => ['https://example.com/about', true],
            'http' => ['http://example.com', true],
            'empty' => ['', false],
            'javascript' => ['javascript:alert(1)', false],
            'data' => ['data:text/html,x', false],
            'protocol-relative' => ['//evil.example/x', false],
            'backslash trick' => ['/\\evil.example', false],
            'bare domain' => ['example.com', false],
            'no host' => ['https://', false],
            'whitespace' => ['/a b', false],
            'too long' => ['/' . str_repeat('a', 300), false],
        ];
    }
}
