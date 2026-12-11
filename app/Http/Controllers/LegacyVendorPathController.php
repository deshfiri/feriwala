<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sends an old "supplier" address to its "vendor" equivalent (D63), with the
 * query string kept, so bookmarks and links in emails sent before the rename
 * still land on the right page.
 *
 * Only the fixed words of the path are renamed, never an identifier or slug
 * that follows them.
 */
class LegacyVendorPathController extends Controller
{
    /** Old path words and what each is called now. */
    private const WORDS = [
        'supplier' => 'vendor',
        'suppliers' => 'vendors',
        'product-suppliers' => 'product-vendors',
    ];

    public function __invoke(Request $request): RedirectResponse
    {
        $segments = explode('/', $request->path());

        foreach ($segments as $index => $segment) {
            if (isset(self::WORDS[$segment])) {
                $segments[$index] = self::WORDS[$segment];
            } elseif (str_starts_with($segment, 'supplier-')) {
                $segments[$index] = 'vendor-'.substr($segment, strlen('supplier-'));
            } elseif ($index > 1) {
                // Past the section's own words: an identifier, left as it is.
                break;
            }
        }

        $query = $request->getQueryString();

        return redirect()->to('/'.implode('/', $segments).($query !== null ? '?'.$query : ''), 301);
    }
}
