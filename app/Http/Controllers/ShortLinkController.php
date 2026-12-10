<?php

namespace App\Http\Controllers;

use App\Domain\Notification\Models\ShortLink;
use Illuminate\Http\RedirectResponse;

/**
 * Where a text message's short link lands: on to the page it stands for. An
 * unknown or expired code is a plain 404, the same for both, so the answer
 * says nothing about which codes exist.
 */
class ShortLinkController extends Controller
{
    public function show(string $code): RedirectResponse
    {
        $link = ShortLink::query()->where('code', $code)->first();

        abort_if($link === null || $link->isExpired(), 404);

        $link->newQuery()->whereKey($link->id)->increment('clicks', 1, ['last_clicked_at' => now()]);

        return redirect()->to($link->target);
    }
}
