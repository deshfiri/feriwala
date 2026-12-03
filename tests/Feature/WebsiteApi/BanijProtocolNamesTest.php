<?php

use App\Domain\Website\Api\RequestSignature;
use App\Domain\Website\Api\WebhookSignature;
use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Models\Website;
use Illuminate\Support\Str;

/**
 * Banij's protocol names are primary — Banij-HMAC-SHA256 and X-Banij-* — and
 * a storefront not updated yet, still sending the Feriwala names, keeps
 * working exactly as before.
 */
beforeEach(function () {
    $this->website = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    [$this->credential, $this->secret] = storefrontCredential($this->website, [CredentialScope::CatalogRead]);
});

function legacySignedSite(object $test, string $scheme, string $timestampHeader, string $nonceHeader)
{
    $timestamp = (string) time();
    $nonce = (string) Str::uuid();
    $path = '/api/storefront/v1/site';
    $signature = RequestSignature::sign($test->secret, RequestSignature::canonical('GET', $path, '', $timestamp, $nonce, ''));

    $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => $scheme.' Credential='.$test->credential->key_id.', Signature='.$signature];

    foreach ([$timestampHeader => $timestamp, $nonceHeader => $nonce] as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    // The storefront API is https only.
    return $test->call('GET', 'https://localhost'.$path, [], [], [], $server);
}

it('accepts the Banij scheme with the X-Banij headers', function () {
    legacySignedSite($this, 'Banij-HMAC-SHA256', 'X-Banij-Timestamp', 'X-Banij-Nonce')->assertOk();
});

it('still accepts a storefront sending the earlier Feriwala names', function () {
    legacySignedSite($this, 'Feriwala-HMAC-SHA256', 'X-Feriwala-Timestamp', 'X-Feriwala-Nonce')->assertOk();
});

it('refuses a scheme it does not know', function () {
    legacySignedSite($this, 'Other-HMAC-SHA256', 'X-Banij-Timestamp', 'X-Banij-Nonce')->assertUnauthorized();
});

it('sends every webhook header under the Banij name and the earlier one', function () {
    $headers = WebhookSignature::withLegacyNames([
        WebhookSignature::HEADER_EVENT => 'website.updated',
        WebhookSignature::HEADER_DELIVERY => '01DELIVERY',
        WebhookSignature::HEADER_TIMESTAMP => '1700000000',
        WebhookSignature::HEADER_SIGNATURE => 'sha256=abc',
    ]);

    expect($headers)->toMatchArray([
        'X-Banij-Event' => 'website.updated', 'X-Feriwala-Event' => 'website.updated',
        'X-Banij-Delivery' => '01DELIVERY', 'X-Feriwala-Delivery' => '01DELIVERY',
        'X-Banij-Timestamp' => '1700000000', 'X-Feriwala-Timestamp' => '1700000000',
        'X-Banij-Signature' => 'sha256=abc', 'X-Feriwala-Signature' => 'sha256=abc',
    ]);
});
