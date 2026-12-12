<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The main menu's way into a Partner's day-to-day website pages (D68):
 * products, coupons and customer messages are kept out of Manage website and
 * open from the menu, on the account's first website; the page itself switches
 * between websites. With no website yet, the websites list explains how to
 * get one.
 */
class WebsiteShortcutController extends Controller
{
    use ResolvesBusinessAccount;

    /** The menu's places, by the route each opens. */
    public const PLACES = [
        'products' => 'websites.products.index',
        'coupons' => 'websites.coupons.index',
        'messages' => 'websites.messages.index',
    ];

    public function __invoke(Request $request, string $place): RedirectResponse
    {
        abort_unless(array_key_exists($place, self::PLACES), 404);

        $website = Website::query()
            ->forAccount($this->businessAccountFor($request))
            ->open()
            ->orderBy('name')
            ->first();

        return $website === null
            ? to_route('websites.index')
            : to_route(self::PLACES[$place], $website->public_id);
    }

    /**
     * The account's websites, for the switcher on a day-to-day page.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function switcherFor(int $accountId): array
    {
        return array_values(Website::query()
            ->where('business_account_id', $accountId)
            ->open()
            ->orderBy('name')
            ->get(['public_id', 'name'])
            ->map(fn (Website $website) => ['id' => $website->public_id, 'name' => $website->name])
            ->all());
    }
}
