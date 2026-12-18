<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Website\Api\StorefrontError;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Where a storefront is sent updates, and the secret they are signed with
 * (contract §7.2a, owner decision D82). Additive to v1.
 *
 * A store that holds the wrong secret, or none, refuses every update. Asked
 * over its own signed connection, which only that store's credential can make,
 * it learns the current secret, and the previous one while that still works, so
 * a rotation or a reconnect heals by itself and nobody pastes a secret again.
 * Logged like every call; the secrets never are.
 */
class WebhookSecretController extends StorefrontController
{
    public function __invoke(Request $request): JsonResponse|Response
    {
        $website = $this->website($request);

        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->where('website_id', $website->id)->first();

        if ($endpoint === null) {
            return StorefrontError::respond($request, 404, 'webhook_not_configured', 'No webhook address is set for this website yet.');
        }

        $previousWorks = $endpoint->previous_secret !== null
            && ($endpoint->store_on_previous_secret_since !== null
                || $endpoint->previous_secret_expires_at === null
                || $endpoint->previous_secret_expires_at->isFuture());

        return new JsonResponse([
            'webhook' => [
                'url' => $endpoint->url,
                'secret' => $endpoint->secret,
                'previous_secret' => $previousWorks ? $endpoint->previous_secret : null,
                'previous_secret_expires_at' => $previousWorks ? $endpoint->previous_secret_expires_at?->toIso8601String() : null,
                'active' => $endpoint->is_active,
            ],
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
