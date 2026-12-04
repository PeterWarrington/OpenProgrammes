<?php
declare (strict_types = 1);

namespace App\DsShared\Helpers;

use BBC\ProgrammesPagesService\Domain\Entity\ProgrammeItem;
use BBC\ProgrammesPagesService\Domain\Enumeration\MediaTypeEnum;

/**
 * Where playing a programme item takes you.
 *
 * This used to be the fork between three off-site players - iPlayer for
 * video, Playspace for radio audio, the programme's own page for everything
 * else - and twelve presenters asked it which. Media is now an uploaded file
 * played in an <audio>/<video> element on this site, so there is nothing to
 * send anyone to: play happens on the page the item is already on.
 *
 * It is kept as a class rather than inlined because those twelve call sites
 * are the whole of the "where does play live" decision, and keeping it in one
 * place is what let it be redirected by editing one file. A deployment that
 * does want to hand playback to something else changes
 * getRouteForProgrammeItem() and nothing else.
 */
class StreamableHelper
{
    /**
     * The route that plays a programme item.
     *
     * Always the item's own page, which carries the player (see
     * App\Ds2013\Presenters\Utilities\Player). Callers that are already on
     * that page embed the player instead of linking; the rest - listings,
     * schedules, CTAs on an overlay - link here, and add the `play` fragment
     * so the browser lands on the player.
     */
    public function getRouteForProgrammeItem(ProgrammeItem $programmeItem): string
    {
        return 'find_by_pid';
    }

    /**
     * Whether to present an item as listening rather than watching: wording,
     * icon, and which of <audio>/<video> the player uses when there is no
     * uploaded file to take the answer from.
     *
     * An item with no media type recorded is treated as audio if it came from
     * a radio network, which is the only signal available before a file is
     * attached. (Attaching one sets the media type - see
     * App\Media\MediaUploader - so this is a fallback, not the normal path.)
     */
    public function shouldTreatProgrammeItemAsAudio(ProgrammeItem $programmeItem): bool
    {
        if ($programmeItem->isAudio()) {
            return true;
        }
        if ($programmeItem->getMediaType() == MediaTypeEnum::UNKNOWN) {
            $network = $programmeItem->getNetwork();
            if (!is_null($network) && $network->isRadio()) {
                return true;
            }
        }
        return false;
    }
}
