<?php
declare(strict_types = 1);

namespace App\ValueObject;

use BBC\ProgrammesPagesService\Domain\Entity\CoreEntity;
use BBC\ProgrammesPagesService\Domain\Entity\Image;
use BBC\ProgrammesPagesService\Domain\Entity\Network;
use BBC\ProgrammesPagesService\Domain\Entity\Service;
use BBC\ProgrammesPagesService\Domain\ValueObject\Pid;

class MetaContext
{
    /**
     * The pid of the fallback image. Opaque, and deliberately not a stored
     * file: see the constructor.
     */
    private const FALLBACK_IMAGE_PID = 'p9hld1ng';

    /** @var string */
    private $description = '';

    /** @var Image */
    private $image;

    /** @var bool */
    private $isRadio = false;

    /** @var string */
    private $titlePrefix = '';

    /** @var string */
    private $canonicalUrl = '';

    /** @var bool */
    private $showAdverts = false;

    /** @var string */
    private $projectSpace = 'none';

    /** @var CoreEntity|Network */
    private $context;

    /** @var  bool */
    private $metaNoIndex;

    /**
     * The broadcaster's name, from the `brand_name` parameter.
     *
     * It is a CONSTRUCTOR ARGUMENT and not a literal because this class is
     * where the page title and the fallback social image are decided, and
     * both of those used to name the BBC. Nothing builds a MetaContext by
     * hand: App\ValueObject\MetaContextFactory is the one place the
     * parameter is read, and App\Controller\BaseController goes through it.
     *
     * An empty string is the "nobody told us" case, and it degrades to no
     * prefix at all rather than to somebody else's brand.
     *
     * @var string
     */
    private $brandName;

    public function __construct(
        $context = null,
        string $canonicalUrl = '',
        bool $metaNoIndex = false,
        $overriddenDescription = null,
        string $brandName = ''
    ) {
        $this->canonicalUrl = $canonicalUrl;
        $this->context = $context;
        $this->metaNoIndex = $metaNoIndex;
        $this->brandName = $brandName;
        if ($context instanceof CoreEntity) {
            $this->description = $context->getShortSynopsis();
            $this->image = $context->getImage();
            $this->isRadio = $context->isRadio();
            $this->titlePrefix = $this->coreEntityTitlePrefix($context);
            $this->projectSpace = $context->getOption('project_space') ?? 'none';

            if ($context->getNetwork()) {
                $this->showAdverts = $context->getNetwork()->isAllowedAdverts();
            }
        } elseif ($context instanceof Service) {
            $this->isRadio = $context->isRadio();
            $this->titlePrefix = $context->getName();

            if ($context->getNetwork()) {
                $this->image = $context->getNetwork()->getImage();
            }
        }

        if ($this->image === null) {
            // The social-card image for a page whose subject has none of its
            // own. App\Controller\ImageController answers any recipe of any
            // pid with a flat placeholder at the requested aspect ratio, so
            // the pid here does not have to name a stored file - but it does
            // have to be a valid pid (8+ lower-case alphanumerics, no
            // vowels), because every presenter builds a URL from it.
            $label = $this->brandName !== '' ? $this->brandName : 'Placeholder image';
            $this->image = new Image(
                new Pid(self::FALLBACK_IMAGE_PID),
                $label,
                $label,
                $label,
                'standard',
                'png'
            );
        }
        if ($overriddenDescription) {
            $this->description = $overriddenDescription;
        }
    }

    public function canonicalUrl(): string
    {
        return $this->canonicalUrl;
    }

    public function context()
    {
        return $this->context;
    }

    public function description(): string
    {
        return $this->description;
    }

    /**
     * The `fb:pages` meta tag's value, which is empty here.
     *
     * `fb:pages` is a claim that the page belongs to a particular set of
     * Facebook pages, and the upstream site listed the broadcaster's own
     * fifty-odd page ids. Those are not ours to assert, and a page id is not
     * something this application can derive from anything it knows - so the
     * list is gone and the templates omit the tag when this is empty. A
     * deployment that wants it adds its own ids here, or better, a parameter.
     */
    public function getFacebookPageIds(): string
    {
        return '';
    }

    public function image(): Image
    {
        return $this->image;
    }

    public function isRadio(): bool
    {
        return $this->isRadio;
    }

    public function titlePrefix(): string
    {
        return $this->titlePrefix;
    }

    public function getProjectSpace(): string
    {
        return $this->projectSpace;
    }

    public function showAdverts(): bool
    {
        return $this->showAdverts;
    }

    public function metaNoIndex(): bool
    {
        return $this->metaNoIndex;
    }

    /**
     * The `<title>` prefix: the network the programme belongs to, else the
     * broadcaster, else nothing.
     *
     * Almost every programme has a network, so the fallback is rare - but it
     * is the whole title of a page about a programme that has not been given
     * a master brand yet, which is a thing Admin lets you create.
     */
    private function coreEntityTitlePrefix(CoreEntity $coreEntity): string
    {
        $prefix = $this->brandName === '' ? '' : $this->brandName . ' - ';
        if ($coreEntity->getTleo()->getNetwork()) {
            $prefix = $coreEntity->getTleo()->getNetwork()->getName() . ' - ';
        }

        $longerTitleParts = [];
        foreach (array_reverse($coreEntity->getAncestry()) as $ancestor) {
            $longerTitleParts[] = $ancestor->getTitle();
        }

        $prefix .= implode(', ', $longerTitleParts);
        return $prefix;
    }
}
