<?php

namespace App\Domain\StoreUpdate\Actions;

use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Jobs\AskStoreToUpdate;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use App\Domain\Website\Api\RequestSignature;
use App\Domain\Website\LocalAddress;
use App\Domain\Website\Models\WebsiteCredential;
use App\Domain\Website\WebsiteAddresses;
use App\Integrations\Store\Exceptions\StorePlatformException;
use App\Integrations\Store\Support\OutboundAddressGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tells a store to look for an update, or to carry on with one (D49).
 *
 * Says nothing about what to install: the store asks that itself. Signed with
 * the store's own token, so nobody else can set a store working. A store may be
 * slow to answer because it is busy; only what it reports counts.
 */
class AskStore
{
    public const PATH = '/banij/update';

    public function __construct(
        protected HttpFactory $http,
        protected WebsiteAddresses $addresses,
        protected OutboundAddressGuard $guard,
    ) {}

    public function handle(StoreUpdate $update): void
    {
        Cache::forever(AdvanceStoreRollout::WORKER_SEEN, CarbonImmutable::now()->toIso8601String());
        $update->refresh();

        if ($update->status->isFinished()) {
            return;
        }

        // Never round and round, whatever a store reports.
        if ($update->asks >= (int) config('store_updates.most_asks')) {
            $update->finish(StoreUpdateStatus::Failed, 'went_silent');

            return;
        }

        $update->forceFill([
            'status' => $update->status === StoreUpdateStatus::Waiting ? StoreUpdateStatus::Asked : $update->status,
            'asks' => $update->asks + 1,
            'asked_at' => CarbonImmutable::now(),
        ])->save();

        /** @var WebsiteCredential|null $credential */
        $credential = WebsiteCredential::query()->active()->where('website_id', $update->website_id)
            ->orderByRaw('last_used_at desc nulls last')->orderByDesc('id')->first();

        if ($credential === null) {
            $update->finish(StoreUpdateStatus::Unreachable, 'not_connected');

            return;
        }

        $home = $this->addresses->home($update->website);
        $options = $home === null ? null : $this->options($home);

        if ($home === null || $options === null) {
            $update->finish(StoreUpdateStatus::Unreachable, 'no_address');

            return;
        }

        $timestamp = (string) CarbonImmutable::now()->getTimestamp();
        $nonce = (string) Str::uuid();
        $body = '{}';

        try {
            $wait = max(0, (int) config('store_updates.ask_wait'));
            $response = $this->http
                ->timeout($wait + 8)
                ->connectTimeout(5)
                ->withOptions($options)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => 'Banij-Store-Updates/1.0',
                    'Authorization' => RequestSignature::authorization($credential->key_id, RequestSignature::sign(
                        $credential->secret,
                        RequestSignature::canonical('POST', self::PATH, '', $timestamp, $nonce, $body),
                    )),
                    RequestSignature::HEADER_TIMESTAMP => $timestamp,
                    RequestSignature::HEADER_NONCE => $nonce,
                    // A store that can work while Banij waits does; an older one answers at once.
                    'X-Banij-Wait' => (string) $wait,
                ])
                ->withBody($body, 'application/json')
                ->post(rtrim($home, '/').self::PATH);

            // Asked again and again and turned away each time, with nothing heard:
            // the reason is worth keeping for whoever looks.
            $update->forceFill(['detail' => $response->successful() ? null : 'HTTP '.$response->status()])->save();

            // It worked while Banij waited and has more to do: carry straight on.
            if ($response->successful() && $response->json('more') === true) {
                AskStoreToUpdate::dispatch($update->id)->delay(now()->addSeconds(2));
            }
        } catch (Throwable) {
            // Busy, or not there. It is asked again, and the page says why it waits.
            $update->forceFill(['detail' => 'No connection'])->save();
        }
    }

    /**
     * Where the connection may go: the checked public address and no other, or a
     * developer's own machine when that is allowed at all.
     *
     * @return array<string, mixed>|null
     */
    protected function options(string $home): ?array
    {
        if (str_starts_with($home, 'http://')) {
            return LocalAddress::enabled() ? ['allow_redirects' => false] : null;
        }

        $host = (string) parse_url($home, PHP_URL_HOST);
        $port = (int) (parse_url($home, PHP_URL_PORT) ?? 443);

        try {
            $address = $this->guard->addressFor($host);
        } catch (StorePlatformException) {
            return null;
        }

        return [
            'allow_redirects' => false,
            'curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address)]],
        ];
    }
}
