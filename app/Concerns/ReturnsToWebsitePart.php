<?php

namespace App\Concerns;

use App\Domain\Website\Models\Website;
use App\Domain\Website\WebsiteSections;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Staff who save something on one part of a website's page — its Banij Link,
 * its status — land back on that part (2026-12-18), not on
 * the overview. Which part is read from the address the form was sent from.
 */
trait ReturnsToWebsitePart
{
    protected function toPart(Request $request, Website $website): RedirectResponse
    {
        $part = basename((string) parse_url((string) $request->headers->get('referer'), PHP_URL_PATH));

        if ($part === 'integration') {
            return to_route('admin.websites.integration.show', $website->public_id);
        }

        return array_key_exists($part, WebsiteSections::ADMIN)
            ? to_route('admin.websites.section', ['website' => $website->public_id, 'section' => $part])
            : to_route('admin.websites.show', $website->public_id);
    }
}
