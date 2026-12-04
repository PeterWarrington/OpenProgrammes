<?php
declare(strict_types = 1);

namespace App\Admin\Controller\Api;

use App\Admin\Controller\AdminController;
use App\Admin\Media\PictureThumbnail;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What every JSON endpoint in Admin has in common.
 *
 * Extracted when a third JSON controller appeared, and only then: three
 * copies of a CSRF check is three places for one of them to be forgotten,
 * and the one that is forgotten is the hole.
 *
 * ===================== THE TWO RULES =====================================
 *
 * CSRF IS NOT AUTOMATIC HERE. `App\Admin\Form\Form::handle()` checks the
 * token for a posted form; a JSON endpoint has no Form, so every mutation
 * must call refuseWithoutCsrf() itself against `X-CSRF-Token` or a `_token`
 * member of the body. There is no SecurityBundle in this application to do it
 * for us - see App\Admin\Security\AdminAuthenticator.
 *
 * AUTHENTICATION IS NOT CHECKED HERE AT ALL, and that is correct:
 * App\Admin\Security\AdminFirewallSubscriber is a deny-by-default rule on the
 * `/admin` path prefix running at `kernel.request` priority 64, before the
 * router. A new endpoint under that prefix is protected by existing, with
 * nothing to add to a list and nothing to remember.
 */
abstract class AdminJsonController extends AdminController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            PictureThumbnail::class,
        ]);
    }

    /**
     * The decoded body, or null when it was not JSON.
     *
     * An EMPTY body decodes to `[]` rather than null, because a POST with no
     * body is a legitimate "do the thing" and refusing it as malformed JSON
     * would be a lie about what went wrong.
     *
     * @return array<string, mixed>|null
     */
    protected function body(Request $request): ?array
    {
        $raw = $request->getContent();
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Refuse the request unless it carried a valid CSRF token.
     *
     * Returns the refusal to be returned, or null to carry on - so the call
     * site reads as a guard clause and cannot accidentally ignore the answer
     * the way a thrown-and-caught exception can be.
     *
     * @param array<string, mixed> $body
     */
    protected function refuseWithoutCsrf(Request $request, array $body = []): ?JsonResponse
    {
        $token = (string) ($request->headers->get('X-CSRF-Token')
            ?? ($body['_token'] ?? $request->request->get('_token', '')));

        if ($this->auth()->isCsrfTokenValid($token)) {
            return null;
        }

        return $this->json(
            ['error' => 'This page has been open a long time and its session token has expired. '
                . 'Reload it; nothing was saved.'],
            Response::HTTP_FORBIDDEN
        );
    }

    /**
     * Plain text, as a template that escapes it would render it.
     *
     * Tags out, entities resolved, runs of whitespace collapsed to one space,
     * trimmed, cut to length. `contenteditable` hands over non-breaking
     * spaces and stray `<br>`s from the browser's own idea of a line, and a
     * title that differs from the one that was typed by an invisible
     * character is a bug nobody can see.
     *
     * Everything these endpoints write is plain: the public templates render
     * it escaped, so there is no HTML to store and nothing for
     * App\Admin\Editorial\HtmlSanitiser to do. Rich HTML stays confined to
     * the two content-block fields that have always had it.
     */
    protected function plain(string $value, int $max): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = preg_replace('#<br\s*/?>#i', "\n", $value) ?? $value;
        $value = strip_tags($value);
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = str_replace("\xC2\xA0", ' ', $value);
        $value = preg_replace('/[ \t]+/', ' ', $value) ?? $value;
        $value = preg_replace('/\n{3,}/', "\n\n", $value) ?? $value;

        return mb_substr(trim($value), 0, $max);
    }

    /**
     * JSON gives ids as strings as often as ints.
     *
     * This is the exact shape of the one real bug Admin core found, and the
     * reason it is a named method rather than a cast at each call site.
     *
     * @param mixed $value
     */
    protected function intOrNull($value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        return null;
    }

    /**
     * `kind:id` -> [kind, id].
     *
     * The id stays a STRING. Most subjects are row ids, but a featured item
     * is addressed by its pid, and coercing here would turn `p0abcdef` into 0
     * and write to whatever row 0 is.
     *
     * @return array{0: string, 1: string}
     */
    protected function subject(string $subject): array
    {
        $parts = explode(':', $subject, 2);

        return [(string) ($parts[0] ?? ''), trim((string) ($parts[1] ?? ''))];
    }

    /**
     * A thumbnail address for one picture, by pid.
     *
     * Goes through App\Admin\Media\PictureThumbnail rather than concatenating
     * `.jpg`, which is the bug that made a PNG render correctly on a
     * programme page and as a placeholder in the picture chooser.
     */
    protected function thumbnail(string $pid, string $extension = ''): string
    {
        return $this->get(PictureThumbnail::class)->address($pid, $extension);
    }
}
