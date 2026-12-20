<?php
declare(strict_types = 1);

namespace Tests\App\Site;

use App\Site\SiteSettings;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DBALException;
use PHPUnit\Framework\TestCase;

class SiteSettingsTest extends TestCase
{
    private function settings(array $rows): SiteSettings
    {
        $connection = $this->createMock(Connection::class);
        $stored = [];
        foreach ($rows as $name => $value) {
            $stored[] = ['name' => $name, 'value' => json_encode($value)];
        }
        $connection->method('fetchAll')->willReturn($stored);

        return new SiteSettings($connection, 'OpenProgrammes', 'OP', '', '');
    }

    public function testNothingStoredIsTheSiteAsBefore()
    {
        $settings = $this->settings([]);

        $this->assertSame(['mode' => 'none', 'content_id' => null, 'pid' => null, 'title' => '', 'url' => '', 'synopsis' => '', 'image_pid' => null], $settings->homepageFeatured());
        $this->assertSame(['mode' => 'automatic', 'pids' => []], $settings->homepageShelves());
        $this->assertNull($settings->navigation());
        $this->assertSame([], $settings->footerLinks());
        $this->assertSame('OpenProgrammes', $settings->brandName());
        $this->assertSame('OP', $settings->brandShortName());
    }

    public function testAMissingTableIsTheSameAsNothingStored()
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAll')->willThrowException(new DBALException('no such table'));
        $settings = new SiteSettings($connection, 'OpenProgrammes', 'OP', '', '');

        $this->assertSame('OpenProgrammes', $settings->brandName());
        $this->assertSame('automatic', $settings->homepageShelves()['mode']);
    }

    public function testStoredBrandingOverridesAndBlankFallsBack()
    {
        $settings = $this->settings([SiteSettings::SITE_BRANDING => [
            'name' => 'My Programmes', 'shortName' => '  ', 'tagline' => 'Clips', 'url' => '',
        ]]);

        $this->assertSame('My Programmes', $settings->brandName());
        $this->assertSame('OP', $settings->brandShortName());
        $this->assertSame('Clips', $settings->brandTagline());
    }

    public function testChosenShelvesKeepTheirOrderWithoutDuplicates()
    {
        $settings = $this->settings([SiteSettings::HOMEPAGE_SHELVES => [
            'mode' => 'chosen', 'pids' => ['p002', 'p001', 'p002', '', 7],
        ]]);

        $this->assertSame(['mode' => 'chosen', 'pids' => ['p002', 'p001']], $settings->homepageShelves());
    }

    public function testEverySectionIsShownInOrderByDefault()
    {
        $this->assertSame(
            ['clips', 'shelves', 'programmes', 'features', 'channels'],
            $this->settings([])->homepageSections()
        );
    }

    public function testSectionsKeepTheirOrderAndUnmentionedOnesAreAppended()
    {
        $settings = $this->settings([SiteSettings::HOMEPAGE_SECTIONS => [
            ['key' => 'features', 'visible' => true],
            ['key' => 'clips', 'visible' => false],
            ['key' => 'nonsense', 'visible' => true],
            ['key' => 'features', 'visible' => false],
            ['key' => 'channels'],
        ]]);

        $this->assertSame(['features', 'channels', 'shelves', 'programmes'], $settings->homepageSections());
        $this->assertSame(
            ['key' => 'clips', 'visible' => false],
            $settings->homepageSectionList()[1]
        );
    }

    public function testAChosenFeaturedWithoutAnArticleIsNothing()
    {
        $settings = $this->settings([SiteSettings::HOMEPAGE_FEATURED => ['mode' => 'chosen', 'content_id' => '']]);

        $this->assertSame(['mode' => 'none', 'content_id' => null, 'pid' => null, 'title' => '', 'url' => '', 'synopsis' => '', 'image_pid' => null], $settings->homepageFeatured());
    }

    public function testTheNewestArticleAutomatically()
    {
        $settings = $this->settings([SiteSettings::HOMEPAGE_FEATURED => ['mode' => 'automatic', 'content_id' => 'ignored']]);

        $this->assertSame(['mode' => 'automatic', 'content_id' => null, 'pid' => null, 'title' => '', 'url' => '', 'synopsis' => '', 'image_pid' => null], $settings->homepageFeatured());
    }

    public function testAChosenFeaturedArticle()
    {
        $settings = $this->settings([SiteSettings::HOMEPAGE_FEATURED => ['mode' => 'chosen', 'content_id' => 'abc']]);

        $this->assertSame(['mode' => 'chosen', 'content_id' => 'abc', 'pid' => null, 'title' => '', 'url' => '', 'synopsis' => '', 'image_pid' => null], $settings->homepageFeatured());
    }

    public function testUnsafeFooterLinksAreDroppedOnTheWayOut()
    {
        $settings = $this->settings([SiteSettings::SITE_FOOTER_LINKS => [
            ['label' => 'About', 'url' => '/about'],
            ['label' => 'Bad', 'url' => 'javascript:alert(1)'],
            ['label' => '', 'url' => '/no-label'],
        ]]);

        $this->assertSame([['label' => 'About', 'url' => '/about']], $settings->footerLinks());
    }
}
