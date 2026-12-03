<?php

namespace App\Http\Controllers\Api;

use App\Domain\StoreUpdate\Actions\TakeStoreRelease;
use App\Domain\StoreUpdate\Exceptions\StoreUpdateRefused;
use App\Domain\StoreUpdate\Models\StoreRelease;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A new storefront version arriving (D49). Nobody signs in: what is sent is
 * taken only because it carries a genuine signature.
 */
class StoreReleaseController extends Controller
{
    public function __construct(protected TakeStoreRelease $releases) {}

    public function store(Request $request): JsonResponse
    {
        $sent = $request->validate([
            'manifest' => ['required', 'string', 'max:700000'],
            'signature' => ['required', 'string', 'max:200'],
        ]);
        $raw = base64_decode($sent['manifest'], true);

        try {
            [$release, $missing] = $this->releases->begin($raw === false ? '' : $raw, $sent['signature']);
        } catch (StoreUpdateRefused $refused) {
            return $this->refused($refused);
        }

        return new JsonResponse(['version' => $release->version, 'status' => $release->status, 'missing' => $missing], 201);
    }

    public function chunk(Request $request, string $version, int $piece): JsonResponse
    {
        try {
            $this->releases->piece($this->release($version), $piece, (string) $request->getContent());
        } catch (StoreUpdateRefused $refused) {
            return $this->refused($refused);
        }

        return new JsonResponse(['received' => $piece]);
    }

    public function complete(string $version): JsonResponse
    {
        try {
            $release = $this->releases->complete($this->release($version));
        } catch (StoreUpdateRefused $refused) {
            return $this->refused($refused);
        }

        return new JsonResponse(['version' => $release->version, 'status' => $release->status]);
    }

    protected function release(string $version): StoreRelease
    {
        /** @var StoreRelease $release */
        $release = StoreRelease::query()->where('version', $version)->firstOrFail();

        return $release;
    }

    protected function refused(StoreUpdateRefused $refused): JsonResponse
    {
        return new JsonResponse(['message' => $refused->getMessage()], 422);
    }
}
