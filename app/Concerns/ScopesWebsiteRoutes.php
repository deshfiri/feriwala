<?php

namespace App\Concerns;

use App\Domain\Website\WebsiteSections;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Lets one website controller answer on two sets of routes: the partner's own
 * (`websites.*`) and the platform's (`admin.websites.*`).
 *
 * Everything a controller redirects to goes through {@see named()}, and its pages
 * are told which side they are on through {@see scope()}, so a staff member who
 * saves a setting lands back on the admin page, not on one they cannot open.
 * See {@see ResolvesWebsiteForStaff} for the staff side.
 */
trait ScopesWebsiteRoutes
{
    /**
     * What a route name starts with on this side: nothing for the partner,
     * `admin.` for platform staff.
     */
    protected function routePrefix(): string
    {
        return '';
    }

    /**
     * The route name as it is called on this side.
     */
    protected function named(string $route): string
    {
        return $this->routePrefix().$route;
    }

    /**
     * Back to a page shown in parts, at the part the form was on: the part
     * the address the form was sent from names — `/settings/{part}`, or the
     * older `?section=`.
     */
    protected function toSection(Request $request, string $route, string $website): RedirectResponse
    {
        $referer = (string) $request->headers->get('referer');
        parse_str((string) parse_url($referer, PHP_URL_QUERY), $query);
        $section = preg_match('#/settings/([a-z]{1,20})/?$#', (string) parse_url($referer, PHP_URL_PATH), $match) === 1
            ? $match[1]
            : ($query['section'] ?? null);

        return WebsiteSections::isSetting($section)
            ? to_route($this->named('websites.settings.section'), ['website' => $website, 'section' => $section])
            : to_route($this->named($route), ['website' => $website]);
    }

    /**
     * What the page is told so it links, and posts, to this side's routes.
     *
     * @return 'partner'|'admin'
     */
    protected function scope(): string
    {
        return $this->routePrefix() === '' ? 'partner' : 'admin';
    }
}
