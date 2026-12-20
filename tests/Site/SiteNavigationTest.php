<?php
declare(strict_types = 1);

namespace Tests\App\Site;

use App\Site\SiteNavigation;
use PHPUnit\Framework\TestCase;

class SiteNavigationTest extends TestCase
{
    private function builtins(bool $schedules = true): array
    {
        return [
            'home' => ['label' => 'Programmes', 'href' => '/programmes', 'routes' => ['home'], 'available' => true],
            'clips' => ['label' => 'Clips', 'href' => '/programmes/clips', 'routes' => ['clips_index'], 'available' => true],
            'schedules' => ['label' => 'Schedules', 'href' => '/schedules', 'routes' => ['schedules'], 'available' => $schedules],
        ];
    }

    private function labels(array $items): array
    {
        return array_column($items, 'label');
    }

    public function testNothingStoredIsTheBuiltInsInOrder()
    {
        $items = SiteNavigation::items(null, $this->builtins(), 'home', '/programmes');

        $this->assertSame(['Programmes', 'Clips', 'Schedules'], $this->labels($items));
        $this->assertTrue($items[0]['current']);
        $this->assertFalse($items[1]['current']);
    }

    public function testStoredOrderLabelsAndHiding()
    {
        $items = SiteNavigation::items([
            ['builtin' => 'clips', 'label' => 'All clips', 'visible' => true],
            ['label' => 'Drama', 'url' => '/programmes/p0000001', 'visible' => true],
            ['builtin' => 'home', 'label' => '', 'visible' => false],
        ], $this->builtins(), 'clips_index', '/programmes/clips');

        // Schedules was not in the stored list, so it is appended, shown.
        $this->assertSame(['All clips', 'Drama', 'Schedules'], $this->labels($items));
        $this->assertTrue($items[0]['current']);
    }

    public function testACustomLinkIsCurrentOnItsOwnPath()
    {
        $stored = [['label' => 'Drama', 'url' => '/programmes/p0000001?x=1', 'visible' => true]];

        $here = SiteNavigation::items($stored, $this->builtins(), 'find_by_pid', '/programmes/p0000001');
        $elsewhere = SiteNavigation::items($stored, $this->builtins(), 'find_by_pid', '/programmes/p0000002');

        $this->assertTrue($here[0]['current']);
        $this->assertFalse($elsewhere[0]['current']);
    }

    public function testAnAbsoluteLinkIsNeverCurrent()
    {
        $items = SiteNavigation::items(
            [['label' => 'Blog', 'url' => 'https://example.com/programmes', 'visible' => true]],
            $this->builtins(),
            'home',
            '/programmes'
        );

        $this->assertFalse($items[0]['current']);
    }

    public function testSchedulesStaysAwayWithNoScheduleEvenIfShown()
    {
        $items = SiteNavigation::items(
            [['builtin' => 'schedules', 'label' => 'Listings', 'visible' => true]],
            $this->builtins(false),
            'home',
            '/programmes'
        );

        $this->assertNotContains('Listings', $this->labels($items));
    }

    public function testUnsafeOrUnknownEntriesAreDropped()
    {
        $entries = SiteNavigation::entries([
            ['label' => 'Bad', 'url' => 'javascript:alert(1)'],
            ['builtin' => 'nonsense', 'label' => 'X'],
            ['builtin' => 'clips', 'label' => 'One'],
            ['builtin' => 'clips', 'label' => 'Twice'],
        ], $this->builtins());

        $this->assertSame(['clips', 'home', 'schedules'], array_column($entries, 'builtin'));
        $this->assertSame('One', $entries[0]['label']);
    }
}
