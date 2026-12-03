<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Audit\Models\AuditLog;
use App\Domain\StoreUpdate\Actions\AdvanceStoreRollout;
use App\Domain\StoreUpdate\Actions\AskStore;
use App\Domain\StoreUpdate\Actions\HearFromStore;
use App\Domain\StoreUpdate\Enums\RolloutStatus;
use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Jobs\AskStoreToUpdate;
use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\StoreUpdate\Models\StoreRelease;
use App\Domain\StoreUpdate\Models\StoreRollout;
use App\Domain\Website\Api\RequestSignature;
use App\Domain\Website\Models\Website;
use App\Integrations\Store\Contracts\HostResolver;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * D49: a genuine storefront version arrives, a Super Admin sends it to a test
 * store and then to every store in groups, and each store says how it went.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    config(['inertia.ssr.enabled' => false, 'store_updates.disk' => 'local']);
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();

    $pair = sodium_crypto_sign_keypair();
    $this->private = sodium_crypto_sign_secretkey($pair);
    config(['store_updates.public_keys' => [base64_encode(sodium_crypto_sign_publickey($pair))]]);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);

    $provider = Mockery::mock(TwoFactorAuthenticationProvider::class)->shouldIgnoreMissing();
    $provider->shouldReceive('verify')->andReturnUsing(fn ($secret, $code) => $code === '123456');
    $this->app->instance(TwoFactorAuthenticationProvider::class, $provider);
});

/** @return array{manifest: string, signature: string, pieces: list<string>} */
function storeUpdateVersion(string $version, ?string $private = null, array $facts = []): array
{
    $pieces = ['first-'.$version, 'second-'.$version];
    $raw = json_encode([
        'format' => 1, 'version' => $version, 'notes' => 'Better cards', 'commit' => 'abcdef1',
        'package' => ['size' => strlen(implode('', $pieces)), 'sha256' => hash('sha256', implode('', $pieces)), 'chunks' => array_map(fn ($piece) => hash('sha256', $piece), $pieces)],
        'entries' => 1, 'files' => ['VERSION' => 'x'], ...$facts,
    ]);

    return ['manifest' => base64_encode($raw), 'signature' => base64_encode(sodium_crypto_sign_detached($raw, $private ?? test()->private)), 'pieces' => $pieces];
}

function storeUpdatePiece(string $version, int $piece, string $bytes): TestResponse
{
    return test()->call('PUT', "/api/store-releases/{$version}/chunks/{$piece}", server: ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], content: $bytes);
}

function storeUpdateArrive(string $version): StoreRelease
{
    $sent = storeUpdateVersion($version);
    test()->postJson('/api/store-releases', ['manifest' => $sent['manifest'], 'signature' => $sent['signature']])->assertCreated();

    foreach ($sent['pieces'] as $at => $bytes) {
        storeUpdatePiece($version, $at, $bytes)->assertOk();
    }

    test()->postJson("/api/store-releases/{$version}/complete")->assertOk()->assertJsonPath('status', 'ready');

    return StoreRelease::query()->where('version', $version)->sole();
}

/** A connected store that said which version it runs. */
function storeUpdateStore(?string $version = '1.1.0'): Website
{
    $website = Website::factory()->forAccount(websiteTestAccount())->active()->create();
    [$website->credential, $website->token] = storefrontCredential($website);

    if ($version !== null) {
        StoreInstallation::query()->create(['website_id' => $website->id, 'version' => $version, 'seen_at' => now()]);
    }

    return $website;
}

function storeUpdateCall(Website $website, string $path, array $query = [], ?array $body = null): TestResponse
{
    return storefrontCall($website->credential, $website->token, $path, $query, $body === null ? 'GET' : 'POST', $body === null ? '' : (string) json_encode($body),
        $body === null ? [] : ['headers' => ['Content-Type' => 'application/json']]);
}

function storeUpdateTest(StoreRelease $release, Website $website): StoreRollout
{
    test()->actingAs(test()->admin)->post(route('admin.store-updates.test', $release->public_id), ['website' => $website->public_id, 'code' => '123456'])->assertSessionHasNoErrors();

    return StoreRollout::query()->latest('id')->firstOrFail();
}

/** The store says how it went. */
function storeUpdateSays(StoreRollout $rollout, Website $website, string $state, array $more = []): TestResponse
{
    $update = $rollout->updates()->where('website_id', $website->id)->sole();

    return storeUpdateCall($website, 'updates/report', body: [
        'version' => $state === 'updated' ? $rollout->release->version : '1.1.0', 'php' => '8.4.1', 'target' => $rollout->release->version,
        'attempt' => $update->id.'-'.$update->attempt, 'state' => $state, ...$more,
    ])->assertOk();
}

function storeUpdateAdvance(): void
{
    app(AdvanceStoreRollout::class)->handle();
}

describe('a version arriving', function () {
    it('takes a genuine one, piece by piece, also when it was cut off half way', function () {
        $sent = storeUpdateVersion('1.2.0');
        $body = ['manifest' => $sent['manifest'], 'signature' => $sent['signature']];

        $this->postJson('/api/store-releases', $body)->assertCreated()->assertJsonPath('missing', [0, 1]);
        storeUpdatePiece('1.2.0', 0, $sent['pieces'][0])->assertOk();
        $this->postJson('/api/store-releases/1.2.0/complete')->assertUnprocessable();
        $this->postJson('/api/store-releases', $body)->assertCreated()->assertJsonPath('missing', [1]);
        storeUpdatePiece('1.2.0', 1, $sent['pieces'][1])->assertOk();
        $this->postJson('/api/store-releases/1.2.0/complete')->assertOk()->assertJsonPath('status', 'ready');

        expect(StoreRelease::query()->sole())->version->toBe('1.2.0')->notes->toBe('Better cards')->pieces->toBe(2);

        // A finished version is never changed.
        storeUpdatePiece('1.2.0', 0, 'other')->assertUnprocessable();
        $again = storeUpdateVersion('1.2.0', facts: ['notes' => 'Another']);
        $this->postJson('/api/store-releases', ['manifest' => $again['manifest'], 'signature' => $again['signature']])->assertUnprocessable();
    });

    it('takes nothing that is not genuine', function () {
        $stranger = storeUpdateVersion('1.2.0', sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()));
        $this->postJson('/api/store-releases', ['manifest' => $stranger['manifest'], 'signature' => $stranger['signature']])->assertUnprocessable();

        $sent = storeUpdateVersion('1.2.0');
        $this->postJson('/api/store-releases', ['manifest' => base64_encode(base64_decode($sent['manifest']).' '), 'signature' => $sent['signature']])->assertUnprocessable();
        $this->postJson('/api/store-releases', ['manifest' => $sent['manifest'], 'signature' => 'x'])->assertUnprocessable();

        config(['store_updates.public_keys' => []]);
        $this->postJson('/api/store-releases', ['manifest' => $sent['manifest'], 'signature' => $sent['signature']])->assertUnprocessable();

        expect(StoreRelease::query()->count())->toBe(0);
    });

    it('takes no piece the signed list does not name, and no older version', function () {
        $sent = storeUpdateVersion('1.2.0');
        $this->postJson('/api/store-releases', ['manifest' => $sent['manifest'], 'signature' => $sent['signature']])->assertCreated();

        storeUpdatePiece('1.2.0', 0, 'something else')->assertUnprocessable();
        storeUpdatePiece('1.2.0', 9, $sent['pieces'][0])->assertUnprocessable();
        storeUpdatePiece('9.9.9', 0, $sent['pieces'][0])->assertNotFound();

        $older = storeUpdateVersion('1.1.9');
        $this->postJson('/api/store-releases', ['manifest' => $older['manifest'], 'signature' => $older['signature']])->assertUnprocessable();
        expect(Storage::disk('local')->allFiles())->toBe([]);
    });
});

describe('what stores run', function () {
    it('notes the version from the header of any call', function () {
        $website = storeUpdateStore(null);
        storefrontCall($website->credential, $website->token, 'connection', overrides: ['headers' => ['X-Banij-Storefront-Version' => '1.1.0']])->assertOk();
        expect(StoreInstallation::query()->sole())->website_id->toBe($website->id)->version->toBe('1.1.0');

        storefrontCall($website->credential, $website->token, 'connection', overrides: ['headers' => ['X-Banij-Storefront-Version' => '<script>']])->assertOk();
        expect(StoreInstallation::query()->sole()->version)->toBe('1.1.0');
    });

    it('answers a store that has nothing to do, and one from before this', function () {
        $website = storeUpdateStore();
        storeUpdateCall($website, 'updates', ['version' => '1.1.0'])->assertOk()->assertExactJson(['data' => null]);
        storefrontCall($website->credential, $website->token, 'connection')->assertOk();
    });
});

describe('asking a store', function () {
    it('signs with the store\'s own token and says nothing about what to install', function () {
        $website = storeUpdateStore();
        $this->mock(HostResolver::class)->shouldReceive('resolve')->andReturn(['93.184.216.34']);
        Http::fake(['*' => Http::response(['version' => '1.1.0'], 202)]);
        $rollout = storeUpdateTest(storeUpdateArrive('1.2.0'), $website);
        app(AskStore::class)->handle($rollout->updates()->sole());

        Http::assertSent(function (ClientRequest $request) use ($website) {
            $canonical = RequestSignature::canonical('POST', '/banij/update', '', $request->header('X-Banij-Timestamp')[0], $request->header('X-Banij-Nonce')[0], '{}');

            return str_ends_with($request->url(), '/banij/update') && str_starts_with($request->url(), 'https://')
                && $request->body() === '{}'
                && $request->header('Authorization')[0] === RequestSignature::authorization($website->credential->key_id, RequestSignature::sign($website->token, $canonical));
        });
        expect($rollout->updates()->sole())->asks->toBe(1)->status->toBe(StoreUpdateStatus::Asked);
    });

    it('never calls an address inside the platform\'s own network', function () {
        $website = storeUpdateStore();
        $this->mock(HostResolver::class)->shouldReceive('resolve')->andReturn(['10.0.0.5']);
        Http::fake();
        $rollout = storeUpdateTest(storeUpdateArrive('1.2.0'), $website);
        app(AskStore::class)->handle($rollout->updates()->sole());

        Http::assertNothingSent();
        expect($rollout->updates()->sole())->status->toBe(StoreUpdateStatus::Unreachable)->reason->toBe('no_address');
    });
});

it('stops asking a store that goes round in circles', function () {
    config(['store_updates.most_asks' => 3]);
    Http::fake();
    $rollout = storeUpdateTest(storeUpdateArrive('1.2.0'), $website = storeUpdateStore());

    foreach (range(1, 4) as $round) {
        app(AskStore::class)->handle($rollout->updates()->sole());
        $round < 4 && storeUpdateSays($rollout, $website, 'working', ['step' => 'swap']);
    }

    expect($rollout->updates()->sole())->status->toBe(StoreUpdateStatus::Failed)->asks->toBe(3);
});

describe('the test store', function () {
    it('gets the version, its pieces and the list of what it has now, and nobody else does', function () {
        storeUpdateArrive('1.1.0');
        $release = storeUpdateArrive('1.2.0');
        [$website, $other] = [storeUpdateStore(), storeUpdateStore()];
        $rollout = storeUpdateTest($release, $website);
        Queue::assertPushed(AskStoreToUpdate::class);

        $told = storeUpdateCall($website, 'updates', ['version' => '1.1.0'])->assertOk()
            ->assertJsonPath('data.action', 'install')->assertJsonPath('data.version', '1.2.0')
            ->assertJsonPath('data.signature', $release->signature)->json('data');
        expect(base64_decode($told['manifest']))->toBe($release->manifest)
            ->and(json_decode(base64_decode($told['baseline']['manifest']), true)['version'])->toBe('1.1.0');

        storeUpdateCall($website, 'updates/1.2.0/chunks/1')->assertOk()->assertExactJson(['data' => base64_encode('second-1.2.0')]);
        storeUpdateCall($website, 'updates/1.2.0/chunks/2')->assertNotFound();
        storeUpdateCall($website, 'updates/1.1.0/chunks/0')->assertNotFound();
        storeUpdateCall($other, 'updates', ['version' => '1.1.0'])->assertExactJson(['data' => null]);
        storeUpdateCall($other, 'updates/1.2.0/chunks/0')->assertNotFound();

        storeUpdateSays($rollout, $website, 'working', ['step' => 'download']);
        expect($rollout->updates()->sole())->status->toBe(StoreUpdateStatus::Working)->step->toBe('download');

        // Only a store that really runs it has it; another try's answer is not this one's.
        storeUpdateSays($rollout, $website, 'updated', ['version' => '1.1.0']);
        storeUpdateSays($rollout, $website, 'updated', ['attempt' => '0-9']);
        expect($rollout->updates()->sole()->status)->toBe(StoreUpdateStatus::Working);

        storeUpdateSays($rollout, $website, 'updated');
        expect($rollout->updates()->sole()->status)->toBe(StoreUpdateStatus::Updated)
            ->and(StoreInstallation::query()->where('website_id', $website->id)->value('version'))->toBe('1.2.0');
        storeUpdateCall($website, 'updates', ['version' => '1.2.0'])->assertExactJson(['data' => null]);
    });

    it('is chosen by a Super Admin with a fresh code, and only one version goes out at a time', function () {
        $release = storeUpdateArrive('1.2.0');
        $website = storeUpdateStore();
        $url = route('admin.store-updates.test', $release->public_id);

        $this->post($url, ['website' => $website->public_id, 'code' => '123456'])->assertRedirect();
        $this->actingAs(testPlatformStaff(PlatformRole::Admin))->post($url, ['website' => $website->public_id, 'code' => '123456'])->assertForbidden();
        $this->actingAs($website->businessAccount->owner)->post($url, ['website' => $website->public_id, 'code' => '123456'])->assertForbidden();
        $this->actingAs($this->admin)->post($url, ['website' => $website->public_id])->assertSessionHasErrors('code');
        $this->post($url, ['website' => $website->public_id, 'code' => '000000'])->assertSessionHasErrors('code');
        expect(StoreRollout::query()->count())->toBe(0);

        storeUpdateTest($release, $website);
        $this->post($url, ['website' => storeUpdateStore()->public_id, 'code' => '123456'])->assertSessionHasErrors('action');
        expect(AuditLog::query()->where('action', 'store_update.test_started')->count())->toBe(1);
    });

    it('must be a connected store with the updater and an older version', function (?string $version) {
        $release = storeUpdateArrive('1.2.0');
        $website = storeUpdateStore($version);
        $this->actingAs($this->admin)->post(route('admin.store-updates.test', $release->public_id), ['website' => $website->public_id, 'code' => '123456'])->assertSessionHasErrors('action');
        expect(StoreRollout::query()->count())->toBe(0);
    })->with(['no updater' => [null], 'has it' => ['1.2.0'], 'newer' => ['1.3.0']]);
});

describe('every store', function () {
    beforeEach(function () {
        config(['store_updates.groups' => [2, 2], 'store_updates.waits' => [60, 180]]);
        $this->test = storeUpdateStore();
        $this->stores = [storeUpdateStore(), storeUpdateStore(), storeUpdateStore(), storeUpdateStore(), storeUpdateStore()];
        $this->without = storeUpdateStore(null);
        $this->has = storeUpdateStore('1.2.0');
        $this->rollout = storeUpdateTest(storeUpdateArrive('1.2.0'), $this->test);
        $this->send = fn () => $this->actingAs($this->admin)->post(route('admin.store-updates.send', $this->rollout->public_id), ['code' => '123456']);
        $this->status = fn (Website $website) => $this->rollout->updates()->where('website_id', $website->id)->value('status');
    });

    it('waits for the test store, then goes group by group, each after a quiet time', function () {
        ($this->send)()->assertSessionHasErrors('action');
        storeUpdateSays($this->rollout, $this->test, 'updated');
        $this->actingAs($this->admin)->post(route('admin.store-updates.send', $this->rollout->public_id), ['code' => '000000'])->assertSessionHasErrors('code');
        ($this->send)()->assertSessionHasNoErrors();

        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::Running)
            ->and($this->rollout->updates()->orderBy('id')->pluck('group_number')->all())->toBe([0, 1, 1, 2, 2, 3, 3])
            ->and(($this->status)($this->stores[0]))->toBe(StoreUpdateStatus::Asked)
            ->and(($this->status)($this->stores[2]))->toBe(StoreUpdateStatus::Waiting)
            ->and(($this->status)($this->without))->toBe(StoreUpdateStatus::Manual)
            ->and($this->rollout->updates()->where('website_id', $this->has->id)->exists())->toBeFalse();

        storeUpdateSays($this->rollout, $this->stores[0], 'updated');
        storeUpdateAdvance();
        $this->travel(2)->hours();
        storeUpdateAdvance();
        // One store of the group is still at it.
        expect($this->rollout->refresh()->current_group)->toBe(1);

        storeUpdateSays($this->rollout, $this->stores[1], 'updated');
        $this->travel(59)->minutes();
        storeUpdateAdvance();
        expect($this->rollout->refresh()->current_group)->toBe(1);
        $this->travel(2)->minutes();
        storeUpdateAdvance();
        expect($this->rollout->refresh()->current_group)->toBe(2)->and(($this->status)($this->stores[2]))->toBe(StoreUpdateStatus::Asked);

        storeUpdateSays($this->rollout, $this->stores[2], 'updated');
        storeUpdateSays($this->rollout, $this->stores[3], 'skipped', ['reason' => 'changed_files', 'detail' => 'app/Mine.php']);
        $this->travel(181)->minutes();
        storeUpdateAdvance();
        storeUpdateSays($this->rollout, $this->stores[4], 'updated');
        storeUpdateAdvance();

        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::Done)
            ->and($this->rollout->updates()->where('status', StoreUpdateStatus::Updated)->count())->toBe(5);
    });

    it('stops by itself when stores have trouble, and those at work still finish', function () {
        storeUpdateSays($this->rollout, $this->test, 'updated');
        ($this->send)();
        $this->travel(1)->minutes();
        storeUpdateSays($this->rollout, $this->stores[0], 'rolled_back', ['reason' => 'pages', 'detail' => '/']);
        storeUpdateAdvance();
        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::Running);
        storeUpdateSays($this->rollout, $this->stores[1], 'failed', ['reason' => 'fault']);
        storeUpdateAdvance();

        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::Stopped);
        $this->travel(5)->hours();
        storeUpdateAdvance();
        expect(($this->status)($this->stores[2]))->toBe(StoreUpdateStatus::Waiting);

        // Carrying on is a decision, with a code.
        $url = route('admin.store-updates.change', $this->rollout->public_id);
        $this->post($url, ['action' => 'resume'])->assertSessionHasErrors('code');
        $this->post($url, ['action' => 'resume', 'code' => '123456'])->assertSessionHasNoErrors();
        storeUpdateAdvance();
        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::Running)->and(($this->status)($this->stores[2]))->toBe(StoreUpdateStatus::Asked);
    });

    it('can be paused and ended at once, without leaving a store half way', function () {
        storeUpdateSays($this->rollout, $this->test, 'updated');
        ($this->send)();
        storeUpdateCall($this->stores[0], 'updates', ['version' => '1.1.0']);
        $url = route('admin.store-updates.change', $this->rollout->public_id);
        $this->post($url, ['action' => 'pause'])->assertSessionHasNoErrors();

        // The one at work is still told what to do; the one that has not begun is not asked.
        Queue::fake();
        $this->travel(2)->minutes();
        storeUpdateAdvance();
        Queue::assertPushed(AskStoreToUpdate::class, 1);
        storeUpdateCall($this->stores[0], 'updates', ['version' => '1.1.0'])->assertJsonPath('data.action', 'install');

        $this->post($url, ['action' => 'end'])->assertSessionHasErrors('action');
        storeUpdateSays($this->rollout, $this->stores[0], 'updated');
        $this->post($url, ['action' => 'end'])->assertSessionHasNoErrors();

        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::Cancelled)
            ->and(($this->status)($this->stores[1]))->toBe(StoreUpdateStatus::Skipped)
            ->and(($this->status)($this->stores[0]))->toBe(StoreUpdateStatus::Updated);
        storeUpdateCall($this->stores[1], 'updates', ['version' => '1.1.0'])->assertExactJson(['data' => null]);
    });

    it('takes one store, or all of them, back to what they had', function () {
        storeUpdateSays($this->rollout, $this->test, 'updated');
        ($this->send)();
        storeUpdateCall($this->stores[0], 'updates', ['version' => '1.1.0']);
        storeUpdateSays($this->rollout, $this->stores[0], 'updated');
        storeUpdateSays($this->rollout, $this->stores[1], 'updated');

        $one = $this->rollout->updates()->where('website_id', $this->stores[0]->id)->sole();
        $this->post(route('admin.store-updates.store', $one->id), ['action' => 'go_back'])->assertSessionHasErrors('code');
        $this->post(route('admin.store-updates.store', $one->id), ['action' => 'go_back', 'code' => '123456'])->assertSessionHasNoErrors();
        $one->forceFill(['status' => StoreUpdateStatus::Asked])->save();
        storeUpdateCall($this->stores[0], 'updates', ['version' => '1.2.0'])->assertJsonPath('data', ['action' => 'rollback', 'version' => '1.1.0']);
        storeUpdateCall($this->stores[0], 'updates/report', body: ['version' => '1.1.0', 'state' => 'rolled_back', 'reason' => 'asked'])->assertOk();
        expect($one->refresh())->status->toBe(StoreUpdateStatus::RolledBack)->reason->toBe('asked');

        // Going back on request is not trouble.
        storeUpdateAdvance();
        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::Running);

        $this->post(route('admin.store-updates.change', $this->rollout->public_id), ['action' => 'go_back', 'code' => '123456'])->assertSessionHasNoErrors();
        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::GoingBack);

        foreach ([$this->test, $this->stores[1]] as $website) {
            storeUpdateCall($website, 'updates', ['version' => '1.2.0'])->assertJsonPath('data.action', 'rollback');
            storeUpdateCall($website, 'updates/report', body: ['version' => '1.1.0', 'state' => 'rolled_back', 'reason' => 'asked']);
        }

        storeUpdateAdvance();
        expect($this->rollout->refresh()->status)->toBe(RolloutStatus::WentBack);
    });

    it('tries a store again as a new try', function () {
        storeUpdateSays($this->rollout, $this->test, 'failed', ['reason' => 'fault']);
        $update = $this->rollout->updates()->sole();
        $this->post(route('admin.store-updates.store', $update->id), ['action' => 'try_again', 'code' => '123456'])->assertSessionHasNoErrors();

        expect($update->refresh())->attempt->toBe(2)->reason->toBeNull();
        $update->forceFill(['status' => StoreUpdateStatus::Asked])->save();
        storeUpdateCall($this->test, 'updates/report', body: ['version' => '1.1.0', 'target' => '1.2.0', 'attempt' => $update->id.'-1', 'state' => 'failed']);
        expect($update->refresh()->status)->toBe(StoreUpdateStatus::Asked);
    });

    it('gives up on a store that never answers, and on one that goes silent', function () {
        config(['store_updates.asks' => 3]);
        storeUpdateSays($this->rollout, $this->test, 'updated');
        ($this->send)();
        $this->rollout->updates()->where('website_id', $this->stores[0]->id)->update(['asks' => 3]);
        storeUpdateCall($this->stores[1], 'updates', ['version' => '1.1.0']);
        $this->travel(46)->minutes();
        storeUpdateAdvance();

        expect(($this->status)($this->stores[0]))->toBe(StoreUpdateStatus::Unreachable)
            ->and(($this->status)($this->stores[1]))->toBe(StoreUpdateStatus::Failed)
            // One silent store is not the version's fault yet.
            ->and($this->rollout->refresh()->status)->toBe(RolloutStatus::Running);
    });

    it('works only so many stores at once', function () {
        config(['store_updates.groups' => [5, 0], 'store_updates.at_once' => 2]);
        storeUpdateSays($this->rollout, $this->test, 'updated');
        ($this->send)();

        expect($this->rollout->updates()->where('status', StoreUpdateStatus::Asked)->count())->toBe(2);
        storeUpdateSays($this->rollout, $this->stores[0], 'updated');
        storeUpdateAdvance();
        expect($this->rollout->updates()->where('status', StoreUpdateStatus::Asked)->count())->toBe(2);
    });
});

it('never hands out a version that was taken back', function () {
    $release = storeUpdateArrive('1.2.0');
    $website = storeUpdateStore();
    $rollout = storeUpdateTest($release, $website);
    $withdraw = route('admin.store-updates.withdraw', $release->public_id);
    $this->post($withdraw)->assertSessionHasErrors('action');

    $this->post(route('admin.store-updates.change', $rollout->public_id), ['action' => 'end'])->assertSessionHasNoErrors();
    $this->post($withdraw)->assertSessionHasNoErrors();
    $this->post(route('admin.store-updates.test', $release->public_id), ['website' => $website->public_id, 'code' => '123456'])->assertSessionHasErrors('action');

    // Even if a row were left over.
    $rollout->forceFill(['status' => RolloutStatus::Testing])->save();
    $rollout->updates()->update(['status' => StoreUpdateStatus::Asked, 'finished_at' => null]);
    expect(app(HearFromStore::class)->current($website))->toBeNull();
});

it('shows staff the page, and only the Super Admin the buttons', function () {
    storeUpdateArrive('1.2.0');
    $website = storeUpdateStore();
    storeUpdateStore(null);
    $url = route('admin.store-updates.index');

    $this->actingAs($this->admin)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/store-updates/index', false)
        ->where('set_up', true)->where('release.version', '1.2.0')->where('rollout', null)
        ->where('counts', ['stores' => 2, 'ready' => 1, 'without_updater' => 1])
        ->has('stores.data', 2)->has('test_stores', 1)->where('can.manage', true));

    $rollout = storeUpdateTest(StoreRelease::query()->sole(), $website);
    storeUpdateSays($rollout, $website, 'skipped', ['reason' => 'changed_files', 'detail' => 'app/Mine.php']);
    $this->get($url.'?status=skipped')->assertInertia(fn (Assert $page) => $page
        ->has('stores.data', 1)->where('stores.data.0.update.reason', __('store_updates.reasons.changed_files'))
        ->where('stores.data.0.update.can_try_again', true)->where('rollout.is_open', true)
        // What was signed stays off the page.
        ->missing('release.manifest'));

    $this->actingAs(testPlatformStaff(PlatformRole::Admin))->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.manage', false));
    $this->actingAs($website->businessAccount->owner)->get($url)->assertForbidden();
});
