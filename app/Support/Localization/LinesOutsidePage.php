<?php

namespace App\Support\Localization;

use Illuminate\Support\HtmlString;
use Inertia\Ssr\SsrState;

/**
 * A page loaded afresh carries the address of the interface's lines, not the
 * lines themselves (2026-12-25).
 *
 * They were 96% of every such page: some 700 KB, 205 KB on the wire, ahead of
 * anything a browser could draw. On a slow connection that was four seconds of
 * a blank screen at every visit, new tab and reload. The lines now come from an
 * address that names their version, which a browser keeps for a year and starts
 * fetching from the page's head, beside the scripts.
 *
 * The page is still drawn on the server with every line in it; only the copy of
 * the page the browser picks up again (`<script data-page>`) leaves them out.
 */
final class LinesOutsidePage
{
    /**
     * Set by the browser when the lines could not be fetched: the next page
     * then carries them again, as before.
     */
    public const string INLINE_COOKIE = 'banij_lines';

    /**
     * Where this page's lines are fetched from, or null when the page carries
     * them itself.
     *
     * @param  array<string, mixed>  $page
     */
    public static function address(array $page): ?string
    {
        if (request()->cookie(self::INLINE_COOKIE) === 'inline') {
            return null;
        }

        if (! (($page['props']['translations'] ?? null) instanceof InterfaceLines)) {
            return null;
        }

        foreach ($page['onceProps'] ?? [] as $key => $once) {
            if (is_array($once) && ($once['prop'] ?? null) === 'translations') {
                return route('interface-lines', ['key' => $key], false);
            }
        }

        return null;
    }

    /**
     * The page's root, as `<x-inertia::app />` draws it, with the address of the
     * lines where the lines were.
     *
     * @param  array<string, mixed>  $page
     */
    public static function root(array $page, string $id = 'app'): HtmlString
    {
        $state = app(SsrState::class);

        if ($state->page === []) {
            $state->setPage($page);
        }

        // Drawn with every line in it.
        $drawn = $state->dispatch();
        $page = $state->page;
        $address = self::address($page);

        if ($address !== null) {
            $page['props']['translations'] = $address;
        }

        // `<` and `&` written as escapes, so no text in the page (a name, a
        // subject) can end or reshape this script element before its time.
        $script = '<script data-page="'.e($id).'" type="application/json">'.json_encode($page, JSON_HEX_TAG | JSON_HEX_AMP).'</script>';

        if ($drawn === null) {
            return new HtmlString($script.'<div id="'.e($id).'"></div>');
        }

        if ($address === null) {
            return new HtmlString($drawn->body);
        }

        return new HtmlString(self::replacePageScript($drawn->body, $id, $script));
    }

    /**
     * The drawn page with its own copy of the page data swapped for ours. Left
     * as it was when that copy cannot be found.
     */
    private static function replacePageScript(string $body, string $id, string $script): string
    {
        $start = strpos($body, '<script data-page="'.$id.'"');
        $end = $start === false ? false : strpos($body, '</script>', $start);

        if ($start === false || $end === false) {
            return $body;
        }

        return substr($body, 0, $start).$script.substr($body, $end + strlen('</script>'));
    }
}
