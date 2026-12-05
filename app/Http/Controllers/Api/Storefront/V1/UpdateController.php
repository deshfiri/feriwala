<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\StoreUpdate\Actions\HearFromStore;
use App\Domain\StoreUpdate\Actions\TakeStoreRelease;
use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Models\StoreRelease;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A store asking what it should run, fetching it, and saying how it went (D49).
 * The version is signed; Banij only hands it on.
 */
class UpdateController extends StorefrontController
{
    public function show(Request $request, HearFromStore $hear): JsonResponse
    {
        $hear->runs($this->website($request), (string) $request->query('version', ''), is_string($request->query('php')) ? $request->query('php') : null);

        $needs = $request->query('needs');
        $hear->needs($this->website($request), is_string($needs) ? mb_substr($needs, 0, 600) : null);

        return new JsonResponse([
            'data' => $hear->instruction($this->website($request), (string) $request->query('version', '')),
        ]);
    }

    public function chunk(Request $request, string $version, int $piece, HearFromStore $hear, TakeStoreRelease $releases): JsonResponse
    {
        $update = $hear->current($this->website($request));
        $release = $update?->rollout->release;

        // Only what this store is meant to have now.
        abort_unless($release instanceof StoreRelease && $release->version === $version, 404);

        $bytes = $releases->read($release, $piece);

        abort_if($bytes === null, 404);

        return new JsonResponse(['data' => base64_encode($bytes)]);
    }

    public function report(Request $request, HearFromStore $hear): JsonResponse
    {
        /** @var array{version: string, php?: string|null, target?: string|null, attempt?: string|null, state: string, step?: string|null, reason?: string|null, detail?: string|null} $report */
        $report = $request->validate([
            'version' => ['required', 'string', 'max:20'],
            'php' => ['nullable', 'string', 'max:20'],
            'target' => ['nullable', 'string', 'max:20'],
            'attempt' => ['nullable', 'string', 'max:40'],
            'state' => ['required', 'string', Rule::in(['idle', ...array_column(StoreUpdateStatus::cases(), 'value')])],
            'step' => ['nullable', 'string', 'max:20', 'alpha_dash:ascii'],
            'reason' => ['nullable', 'string', 'max:40', 'alpha_dash:ascii'],
            'detail' => ['nullable', 'string', 'max:300'],
        ]);

        $hear->report($this->website($request), $report);

        return new JsonResponse(['data' => null]);
    }
}
