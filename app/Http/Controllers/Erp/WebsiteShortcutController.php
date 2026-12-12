<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Website\Actions\RequestWebsite;
use App\Domain\Website\Models\Website;
use App\Domain\Website\WebsiteImageStore;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The main menu's way into a Partner's website pages (D68): Manage website,
 * and the day-to-day products, coupons and customer messages kept out of it.
 * Each opens on the website last worked on, else the account's first; the
 * page itself switches between websites. With no website yet, the websites
 * list explains how to get one.
 */
class WebsiteShortcutController extends Controller
{
    use ResolvesBusinessAccount;

    /** The session key holding the website last worked on. */
    public const LAST = 'websites.last';

    /** The menu's places, by the route each opens. */
    public const PLACES = [
        'manage' => 'websites.show',
        'products' => 'websites.products.index',
        'coupons' => 'websites.coupons.index',
        'messages' => 'websites.messages.index',
    ];

    public function __invoke(Request $request, string $place): RedirectResponse
    {
        abort_unless(array_key_exists($place, self::PLACES), 404);

        $websites = Website::query()
            ->forAccount($this->businessAccountFor($request))
            ->open();
        $last = $request->session()->get(self::LAST);
        $website = (is_string($last) ? (clone $websites)->where('public_id', $last)->first() : null)
            ?? $websites->orderBy('name')->first();

        return $website === null
            ? to_route('websites.index')
            : to_route(self::PLACES[$place], $website->public_id);
    }

    /**
     * Notes the website a page belongs to, so the menu opens it next time.
     */
    public static function remember(Request $request): void
    {
        $website = $request->route('website');
        $id = $website instanceof Website ? $website->public_id : $website;

        if (is_string($id) && $request->hasSession()) {
            $request->session()->put(self::LAST, $id);
        }
    }

    /**
     * The account's websites, for the switcher on a website's pages: each
     * with its favicon, the mark a shopkeeper knows it by in a browser tab.
     *
     * @return list<array{id: string, name: string, favicon_url: string|null}>
     */
    public static function switcherFor(int $accountId): array
    {
        $images = app(WebsiteImageStore::class);

        return array_values(Website::query()
            ->where('business_account_id', $accountId)
            ->open()
            ->orderBy('name')
            ->get(['public_id', 'name', 'favicon_path'])
            ->map(fn (Website $website) => [
                'id' => $website->public_id,
                'name' => $website->name,
                'favicon_url' => $images->url($website->favicon_path),
            ])
            ->all());
    }

    /** Whether the account's package has room for one more website. */
    public static function canAdd(BusinessAccount $account): bool
    {
        $allowance = app(RequestWebsite::class)->allowance($account);

        return $allowance['allowed'] && ($allowance['remaining'] === null || $allowance['remaining'] > 0);
    }
}
