<?php
declare(strict_types = 1);

namespace Tests\App\Media;

use App\Media\ProgrammeImageFallback;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Brand;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Clip;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Episode;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Image;
use BBC\ProgrammesPagesService\Data\ProgrammesDb\Entity\Series;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

class ProgrammeImageFallbackTest extends TestCase
{
    /** @var ProgrammeImageFallback */
    private $fallback;

    public function setUp()
    {
        $this->fallback = new ProgrammeImageFallback($this->createMock(EntityManagerInterface::class));
    }

    public function testAClipsPictureGoesToEveryAncestorWithNone()
    {
        $brand = new Brand('b0000001', 'A brand');
        $series = new Series('b0000002', 'A series');
        $series->setParent($brand);
        $clip = new Clip('p0000001', 'A clip');
        $clip->setParent($series);
        $still = new Image('p0000009', 'A still from A clip');
        $clip->setImage($still);

        $given = $this->fallback->lendToAncestors($clip);

        $this->assertSame([$series, $brand], $given);
        $this->assertSame($still, $series->getImage());
        $this->assertSame($still, $brand->getImage());
    }

    public function testAnAncestorWithAPictureKeepsIt()
    {
        $brand = new Brand('b0000001', 'A brand');
        $own = new Image('p0000008', 'The brand picture');
        $brand->setImage($own);
        $series = new Series('b0000002', 'A series');
        $series->setParent($brand);
        $clip = new Clip('p0000001', 'A clip');
        $clip->setParent($series);
        $clip->setImage(new Image('p0000009', 'A still'));

        $given = $this->fallback->lendToAncestors($clip);

        $this->assertSame([$series], $given);
        $this->assertSame($own, $brand->getImage());
    }

    public function testAClipWithNoPictureLendsNothing()
    {
        $brand = new Brand('b0000001', 'A brand');
        $clip = new Clip('p0000001', 'A clip');
        $clip->setParent($brand);

        $this->assertSame([], $this->fallback->lendToAncestors($clip));
        $this->assertNull($brand->getImage());
    }

    public function testOnlyClipsLendTheirPicture()
    {
        $brand = new Brand('b0000001', 'A brand');
        $episode = new Episode('p0000002', 'An episode');
        $episode->setParent($brand);
        $episode->setImage(new Image('p0000009', 'An episode picture'));

        $this->assertSame([], $this->fallback->lendToAncestors($episode));
        $this->assertNull($brand->getImage());
    }
}
