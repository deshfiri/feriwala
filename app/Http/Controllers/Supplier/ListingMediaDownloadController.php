<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Storage\ManagedStorage;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierListingMedia;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens a Supplier's own listing image from wherever it actually
 * lives -- its own stored `disk` column, resolved through
 * {@see ManagedStorage} so a file already migrated to Cloudflare R2 is
 * still found there (Supplier Bulk Product Listing batch; beta-critical
 * batch).
 *
 * Never a public URL: a listing is a pre-approval proposal, and this route
 * is the only way its files are ever read, so ownership is checked on every
 * request rather than once at upload time.
 */
class ListingMediaDownloadController extends Controller
{
    public function show(Request $request, string $media, ManagedStorage $storage): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $model = SupplierListingMedia::query()
            ->where('public_id', $media)
            ->whereHas('listing', fn ($query) => $query->where('supplier_id', $supplier->id))
            ->firstOrFail();

        // On R2 it is opened from R2, through a link signed for this one look (D71).
        $link = $storage->signedLink($model->disk, $model->path, $model->mime_type, basename($model->path));

        if ($link !== null) {
            return redirect()->away($link, 302, ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
        }

        return $storage->resolveNamedDisk($model->disk)->response($model->path, null, [
            'Content-Type' => $model->mime_type,
        ]);
    }
}
