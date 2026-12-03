<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Billing\Actions\ConfigureGateway;
use App\Integrations\Payment\Data\GatewayCapability;
use App\Integrations\Payment\PaymentGatewayManager;
use Database\Seeders\RolesAndPermissionsSeeder;

/*
 * What this release ships with each gateway switched to (P2-38, D4, §26.4).
 *
 * One test that states the whole shipped position, so changing any part of it
 * is a deliberate act with a failing test attached rather than a config line
 * somebody edited while looking at something else.
 *
 * SSLCommerz and EPS are the only gateways (D43).
 */

it('ships every gateway but SSLCommerz switched off', function () {
    /*
     * SSLCommerz is the only provider with a live merchant account (D7), and
     * even it is offered only once somebody enters credentials — "enabled" and
     * "available" are different questions.
     *
     * Everything else arrives off. A provider nobody has decided about is off,
     * which is what the config default means.
     */
    $shipped = [];

    foreach (app(PaymentGatewayManager::class)->names() as $name) {
        $shipped[$name] = config("payment.gateways.{$name}.enabled") === true;
    }

    expect($shipped)->toBe([
        'sslcommerz' => true,
        'eps' => false,
    ]);
});

it('has a driver behind both', function () {
    expect(app(PaymentGatewayManager::class)->implemented())->toBe(['sslcommerz', 'eps']);
});

it('gives EPS exactly the capabilities confirmed against its official SDKs, and nothing else', function () {
    /*
     * See EpsGatewayTest for the sources and the live-sandbox confirmation.
     * IPN and refunds stay unimplemented: neither the IPN's AES "Secret Key"
     * nor any refund endpoint appears in EPS's public materials.
     */
    expect(app(PaymentGatewayManager::class)->driver('eps')->capabilities())->toBe([
        GatewayCapability::Initiate,
        GatewayCapability::Verify,
        GatewayCapability::StatusQuery,
    ]);
});

it('will not let EPS be switched on without credentials', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    $manager = testPlatformStaff(PlatformRole::PaymentManager);

    expect(fn () => app(ConfigureGateway::class)->setEnabled($manager, 'eps', true))
        ->toThrow(RuntimeException::class);
});

it('commits no credential for any of them', function () {
    /*
     * §26.4 and §36: credentials live encrypted in settings, never in committed
     * config. A config file holding one would put it in the repository, in every
     * clone of it, and in every backup of those.
     */
    $config = config('payment.gateways');

    foreach ($config as $name => $gateway) {
        // What a gateway may say about itself here: which driver serves it,
        // whether it is switched on, what it is called, and — for a developer
        // with no route to the sandbox — where a local stub stands in; and the
        // public hosts its hosted checkout is served from (D41).
        expect(array_keys($gateway))->each->toBeIn(['driver', 'enabled', 'label', 'sandbox_host', 'checkout_hosts']);

        foreach ($gateway as $key => $value) {
            expect($key)->not->toMatch('/secret|password|token|credential|store_id|api_key/i', $name.'.'.$key.' looks like a credential.')
                ->and(is_string($value) && $value !== '' ? $value : 'x')
                ->not->toMatch('/^(sk_|pk_|live_)/i', $name.'.'.$key.' holds what looks like a key.');
        }
    }
});
