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
use App\Domain\StoreUpdate\Models\StoreUpdate;
use App\Domain\Website\Api\RequestSignature;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteDomain;
use App\Integrations\Store\Contracts\HostResolver;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * D49, D51: a genuine storefront version arrives; a Super Admin pushes it to the
 * stores they choose, one at a time, then releases it — every store that updates
 * automatically gets it, and partners may take it for their own store.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    config(['inertia.ssr.enabled' => false, 'store_updates.disk' => 'local', 'store_updates.at_once' => 1, 'store_updates.stop_in_a_row' => 3]);
    Storage::fake('local');
    Queue::fake();
    Http::preventStrayRequests();
    $this->withoutVite();

    $pair = sodium_crypto_sign_keypair();
    $this->private = sodium_crypto_sign_secretkey($pair);
    config(['store_updates.public_keys' => [base64_encode(sodium_crypto_sign_publickey($pair))]]);
    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    // Their password or passkey, confirmed a moment ago (D91).
    $this->withSession(['auth.password_confirmed_at' => time()]);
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

/** A connected store that said which version it runs; each of its own partner. */
function storeUpdateStore(?string $version = '1.1.0', bool $auto = true): Website
{
    static $made = 0;
    // Named so that stores sort the way they were made: a push goes by name.
    $website = Website::factory()->forAccount(websiteTestAccount())->active()->create(['name' => sprintf('Store %03d', ++$made), 'store_auto_update' => $auto]);
    // Its own domain: the only address a store has (D125).
    $domain = sprintf('store-%03d.example', $made);
    WebsiteDomain::factory()->serving()->create(['website_id' => $website->id, 'domain' => $domain]);
    $website->forceFill(['domain' => $domain])->save();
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

/**
 * The Super Admin pushes a version to these stores.
 *
 * @param  list<Website>  $websites
 */
function storeUpdatePush(StoreRelease $release, array $websites): TestResponse
{
    return test()->actingAs(test()->admin)->post(route('admin.store-updates.push', $release->public_id), [
        'scope' => 'chosen', 'websites' => array_map(fn (Website $website) => $website->public_id, $websites),
    ]);
}

function storeUpdateRelease(StoreRelease $release): TestResponse
{
    return test()->actingAs(test()->admin)->post(route('admin.store-updates.release', $release->public_id));
}

/** A version that has worked at a test store, released. */
function storeUpdateReleased(string $version = '1.2.0'): StoreRelease
{
    $release = storeUpdateArrive($version);
    $test = storeUpdateStore(auto: false);
    storeUpdatePush($release, [$test])->assertSessionHasNoErrors();
    storeUpdateSays($test, 'updated');
    storeUpdateRelease($release)->assertSessionHasNoErrors();

    return $release->refresh();
}

/** The store's newest update. */
function storeUpdateOf(Website $website): ?StoreUpdate
{
    return StoreUpdate::query()->with('rollout.release')->where('website_id', $website->id)->latest('id')->first();
}

/** The store says how its newest update went. */
function storeUpdateSays(Website $website, string $state, array $more = []): TestResponse
{
    $update = storeUpdateOf($website);
    $version = $update->rollout->release->version;

    return storeUpdateCall($website, 'updates/report', body: [
        'version' => $state === 'updated' ? $version : '1.1.0', 'php' => '8.4.1', 'target' => $version,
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

        expect(StoreRelease::query()->sole())->version->toBe('1.2.0')->notes->toBe('Better cards')->pieces->toBe(2)->released_at->toBeNull();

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

    it('takes no piece the signed list does not name', function () {
        $sent = storeUpdateVersion('1.2.0');
        $this->postJson('/api/store-releases', ['manifest' => $sent['manifest'], 'signature' => $sent['signature']])->assertCreated();

        storeUpdatePiece('1.2.0', 0, 'something else')->assertUnprocessable();
        storeUpdatePiece('1.2.0', 9, $sent['pieces'][0])->assertUnprocessable();
        storeUpdatePiece('9.9.9', 0, $sent['pieces'][0])->assertNotFound();
        expect(Storage::disk('local')->allFiles())->toBe([]);
    });

    it('takes an older version too, so stores running it have a list of what they have', function () {
        storeUpdateArrive('1.2.0');
        storeUpdateArrive('1.1.0');

        expect(StoreRelease::query()->orderBy('version_order')->pluck('version')->all())->toBe(['1.1.0', '1.2.0']);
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

    it('keeps what a store says its hosting lacks, and shows it to staff and to the partner', function () {
        $website = storeUpdateStore();

        storeUpdateCall($website, 'updates', ['version' => '1.1.0', 'php' => '8.3.4', 'needs' => 'sodium,dom,not_writable:/public,<b>bad</b>'])->assertOk();

        $installed = StoreInstallation::query()->where('website_id', $website->id)->sole();
        expect($installed->needs)->toBe(['sodium', 'dom', 'not_writable:/public'])
            ->and($installed->php)->toBe('8.3.4')
            ->and($installed->needsInWords())->toBe('the PHP sodium extension, the PHP dom extension, write access to /public');

        $this->actingAs($this->admin)->get(route('admin.store-updates.index'))
            ->assertInertia(fn (Assert $page) => $page->where('stores.data.0.needs', 'the PHP sodium extension, the PHP dom extension, write access to /public'));

        // Fixed at the hosting: the next ask says so, and the warning goes.
        storeUpdateCall($website, 'updates', ['version' => '1.1.0', 'needs' => 'none'])->assertOk();
        expect($installed->refresh()->needs)->toBe([])->and($installed->needsInWords())->toBeNull();

        // A store too old to say anything leaves what is known alone.
        $installed->forceFill(['needs' => ['zip']])->save();
        storeUpdateCall($website, 'updates', ['version' => '1.1.0'])->assertOk();
        expect($installed->refresh()->needs)->toBe(['zip']);
    });

    it('finds a store by its name, address or partner, however it is typed', function () {
        storeUpdateStore();
        $rupa = storeUpdateStore();
        $rupa->businessAccount->forceFill(['name' => 'Rupa Fashion House'])->save();

        // Its partner's name in another order; its address spaced out.
        foreach (['house rupa', implode(' ', str_split((string) $rupa->subdomain, 5))] as $typed) {
            $this->actingAs($this->admin)->get(route('admin.store-updates.index', ['search' => $typed]))
                ->assertInertia(fn (Assert $page) => $page
                    ->has('stores.data', 1)
                    ->where('stores.data.0.id', $rupa->public_id));
        }
    });

    it('answers a store that has nothing to do, and one from before this', function () {
        $website = storeUpdateStore();
        storeUpdateCall($website, 'updates', ['version' => '1.1.0'])->assertOk()->assertExactJson(['data' => null]);
        storefrontCall($website->credential, $website->token, 'connection')->assertOk();
    });

    it('closes an update for a store that already runs the version, instead of asking until it counts as silent', function () {
        $website = storeUpdateStore();
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);

        storeUpdateCall($website, 'updates', ['version' => '1.2.0'])->assertOk()->assertExactJson(['data' => null]);

        expect(storeUpdateOf($website))->status->toBe(StoreUpdateStatus::Updated)->reason->toBe('already_there')
            ->and(StoreInstallation::query()->where('website_id', $website->id)->value('version'))->toBe('1.2.0')
            ->and(StoreRollout::query()->sole()->status)->toBe(RolloutStatus::Done);
    });
});

describe('asking a store', function () {
    it('signs with the store\'s own token and says nothing about what to install', function () {
        $website = storeUpdateStore();
        $this->mock(HostResolver::class)->shouldReceive('resolve')->andReturn(['93.184.216.34']);
        Http::fake(['*' => Http::response(['version' => '1.1.0'], 202)]);
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);
        app(AskStore::class)->handle(storeUpdateOf($website));

        Http::assertSent(function (ClientRequest $request) use ($website) {
            $canonical = RequestSignature::canonical('POST', '/banij/update', '', $request->header('X-Banij-Timestamp')[0], $request->header('X-Banij-Nonce')[0], '{}');

            return str_ends_with($request->url(), '/banij/update') && str_starts_with($request->url(), 'https://')
                && $request->body() === '{}'
                && $request->header('Authorization')[0] === RequestSignature::authorization($website->credential->key_id, RequestSignature::sign($website->token, $canonical));
        });
        expect(storeUpdateOf($website))->asks->toBe(1)->status->toBe(StoreUpdateStatus::Asked)->detail->toBeNull();
    });

    it('waits on the line while the store works, and asks again at once when it has more to do', function () {
        $website = storeUpdateStore();
        $this->mock(HostResolver::class)->shouldReceive('resolve')->andReturn(['93.184.216.34']);
        Http::fake(['*' => Http::sequence()->push(['version' => '1.1.0', 'more' => true], 200)->push(['version' => '1.1.0'], 202)]);
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);
        Queue::fake();
        app(AskStore::class)->handle(storeUpdateOf($website));

        Http::assertSent(fn (ClientRequest $request) => $request->header('X-Banij-Wait')[0] === (string) config('store_updates.ask_wait'));
        Queue::assertPushed(AskStoreToUpdate::class, fn (AskStoreToUpdate $job) => $job->updateId === storeUpdateOf($website)->id && $job->delay !== null);

        // An older store answers at once and says nothing more: asked again on the minute, as before.
        Queue::fake();
        app(AskStore::class)->handle(storeUpdateOf($website));
        Queue::assertNothingPushed();
    });

    it('never calls an address inside the platform\'s own network', function () {
        $website = storeUpdateStore();
        $this->mock(HostResolver::class)->shouldReceive('resolve')->andReturn(['10.0.0.5']);
        Http::fake();
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);
        app(AskStore::class)->handle(storeUpdateOf($website));

        Http::assertNothingSent();
        expect(storeUpdateOf($website))->status->toBe(StoreUpdateStatus::Unreachable)->reason->toBe('no_address');
    });

    it('moves on from a store that turns it away, so the next one need not wait', function () {
        config(['store_updates.refused_asks' => 3, 'store_updates.asks' => 10]);
        [$turnsAway, $next] = [storeUpdateStore(), storeUpdateStore()];
        $this->mock(HostResolver::class)->shouldReceive('resolve')->andReturn(['93.184.216.34']);
        Http::fake(['*' => Http::response('Forbidden', 403)]);
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$turnsAway, $next]);

        foreach (range(1, 3) as $round) {
            app(AskStore::class)->handle(storeUpdateOf($turnsAway));
        }

        expect(storeUpdateOf($turnsAway))->detail->toBe('HTTP 403')->status->toBe(StoreUpdateStatus::Asked);
        storeUpdateAdvance();

        expect(storeUpdateOf($turnsAway))->status->toBe(StoreUpdateStatus::Unreachable)->reason->toBe('turned_away')
            ->and(storeUpdateOf($next)->status)->toBe(StoreUpdateStatus::Asked);
    });

    it('stops asking a store that goes round in circles', function () {
        config(['store_updates.most_asks' => 3]);
        Http::fake();
        $website = storeUpdateStore();
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);

        foreach (range(1, 4) as $round) {
            app(AskStore::class)->handle(storeUpdateOf($website));
            $round < 4 && storeUpdateSays($website, 'working', ['step' => 'swap']);
        }

        expect(storeUpdateOf($website))->status->toBe(StoreUpdateStatus::Failed)->asks->toBe(3);
    });

    it('gives up on a store that never answers, and on one that goes silent', function () {
        config(['store_updates.asks' => 3, 'store_updates.at_once' => 2]);
        [$never, $silent] = [storeUpdateStore(), storeUpdateStore()];
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$never, $silent]);
        storeUpdateOf($never)->forceFill(['asks' => 3])->save();
        storeUpdateCall($silent, 'updates', ['version' => '1.1.0']);
        $this->travel(46)->minutes();
        storeUpdateAdvance();

        expect(storeUpdateOf($never))->status->toBe(StoreUpdateStatus::Unreachable)->reason->toBe('no_answer')
            ->and(storeUpdateOf($silent))->status->toBe(StoreUpdateStatus::Failed)->reason->toBe('went_silent');
    });
});

describe('pushing a version', function () {
    it('gives the chosen store the version, its pieces and the list of what it has now, and nobody else', function () {
        storeUpdateArrive('1.1.0');
        $release = storeUpdateArrive('1.2.0');
        [$website, $other] = [storeUpdateStore(), storeUpdateStore()];
        storeUpdatePush($release, [$website])->assertSessionHasNoErrors()->assertInertiaFlash('toast.type', 'success');
        // On the queue every worker works, even one started without naming its queues.
        Queue::assertPushedOn('default', AskStoreToUpdate::class);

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

        storeUpdateSays($website, 'working', ['step' => 'download']);
        expect(storeUpdateOf($website))->status->toBe(StoreUpdateStatus::Working)->step->toBe('download');

        // Only a store that really runs it has it; another try's answer is not this one's.
        storeUpdateSays($website, 'updated', ['version' => '1.1.0']);
        storeUpdateSays($website, 'updated', ['attempt' => '0-9']);
        expect(storeUpdateOf($website)->status)->toBe(StoreUpdateStatus::Working);

        storeUpdateSays($website, 'updated');
        expect(storeUpdateOf($website)->status)->toBe(StoreUpdateStatus::Updated)
            ->and(StoreInstallation::query()->where('website_id', $website->id)->value('version'))->toBe('1.2.0')
            ->and(StoreRollout::query()->sole())->status->toBe(RolloutStatus::Done)->kind->toBe(StoreRollout::PUSH);
        storeUpdateCall($website, 'updates', ['version' => '1.2.0'])->assertExactJson(['data' => null]);
    });

    it('is for a Super Admin who confirmed their password or passkey, and asks for no code', function () {
        $release = storeUpdateArrive('1.2.0');
        $website = storeUpdateStore();
        $url = route('admin.store-updates.push', $release->public_id);
        $body = ['scope' => 'chosen', 'websites' => [$website->public_id]];

        $this->actingAs(testPlatformStaff(PlatformRole::Admin))->post($url, $body)->assertForbidden();
        $this->actingAs($website->businessAccount->owner)->post($url, $body)->assertForbidden();
        $this->actingAs($this->admin)->post($url, ['scope' => 'chosen'])->assertSessionHasErrors('websites');

        // Not confirmed: asked over the page, or on the confirmation page where that cannot be.
        $this->withSession(['auth.password_confirmed_at' => 0]);
        $this->post($url, $body, ['X-Inertia' => 'true', 'X-Confirm-In-Place' => '1'])
            ->assertStatus(423)
            ->assertHeader('X-Confirm-In-Place', 'user');
        $this->post($url, $body)->assertRedirect(route('password.confirm'));
        expect(StoreRollout::query()->count())->toBe(0);

        $this->withSession(['auth.password_confirmed_at' => time()]);
        storeUpdatePush($release, [$website])->assertSessionHasNoErrors();
        expect(AuditLog::query()->where('action', 'store_update.pushed')->count())->toBe(1);
    });

    it('leaves out a store that has it, one already updating, and one without the updater — and goes one by one across pushes', function () {
        $release = storeUpdateArrive('1.2.0');
        [$busy, $behind, $current, $without] = [storeUpdateStore(), storeUpdateStore(), storeUpdateStore('1.2.0'), storeUpdateStore(null)];

        storeUpdatePush($release, [$busy])->assertSessionHasNoErrors();
        storeUpdatePush($release, [$busy, $behind, $current, $without])->assertSessionHasNoErrors()->assertStatus(302);

        [$first, $second] = StoreRollout::query()->orderBy('id')->get();
        expect($first->updates()->count())->toBe(1)
            ->and($second->updates()->pluck('website_id')->sort()->values()->all())->toBe(collect([$behind->id, $without->id])->sort()->values()->all())
            ->and(storeUpdateOf($without))->status->toBe(StoreUpdateStatus::Manual)->reason->toBe('no_updater')
            // Only one store at work at a time, whichever push it came from.
            ->and(storeUpdateOf($busy)->status)->toBe(StoreUpdateStatus::Asked)
            ->and(storeUpdateOf($behind)->status)->toBe(StoreUpdateStatus::Waiting);

        storeUpdateSays($busy, 'updated');
        expect(storeUpdateOf($behind)->status)->toBe(StoreUpdateStatus::Asked);

        // Nothing to do at all is refused, not an empty push.
        storeUpdatePush($release, [$current])->assertSessionHasErrors('action');
        storeUpdatePush($release, [$behind])->assertSessionHasErrors('action');
        expect(StoreRollout::query()->count())->toBe(2);
    });

    it('can go to every store that is behind', function () {
        $release = storeUpdateArrive('1.2.0');
        $stores = [storeUpdateStore(), storeUpdateStore(), storeUpdateStore('1.2.0')];

        $this->actingAs($this->admin)->post(route('admin.store-updates.push', $release->public_id), ['scope' => 'behind'])->assertSessionHasNoErrors();

        expect(StoreUpdate::query()->pluck('website_id')->sort()->values()->all())->toBe([$stores[0]->id, $stores[1]->id]);
    });

    it('stops by itself when stores in a row have trouble, and another push carries on', function () {
        $release = storeUpdateArrive('1.2.0');
        $stores = [storeUpdateStore(), storeUpdateStore(), storeUpdateStore(), storeUpdateStore(), storeUpdateStore(), storeUpdateStore()];
        storeUpdatePush($release, array_slice($stores, 0, 5));
        storeUpdatePush($release, [$stores[5]]);
        $rollout = StoreRollout::query()->orderBy('id')->firstOrFail();

        storeUpdateSays($stores[0], 'failed', ['reason' => 'fault']);
        storeUpdateSays($stores[1], 'updated');
        storeUpdateSays($stores[2], 'rolled_back', ['reason' => 'pages', 'detail' => '/']);
        storeUpdateSays($stores[3], 'failed', ['reason' => 'fault']);
        // Trouble, but not three in a row.
        expect($rollout->refresh()->status)->toBe(RolloutStatus::Running)
            ->and(storeUpdateOf($stores[5])->status)->toBe(StoreUpdateStatus::Waiting);

        storeUpdateSays($stores[4], 'failed', ['reason' => 'fault']);

        expect($rollout->refresh())->status->toBe(RolloutStatus::Stopped)->stopped_because->toBe('trouble')
            // The other push's store is not this one's trouble.
            ->and(storeUpdateOf($stores[5])->status)->toBe(StoreUpdateStatus::Asked);
    });

    it('carries a stopped push on only once confirmed, and counts trouble afresh', function () {
        $stores = [storeUpdateStore(), storeUpdateStore(), storeUpdateStore(), storeUpdateStore()];
        storeUpdatePush(storeUpdateArrive('1.2.0'), $stores);
        $rollout = StoreRollout::query()->sole();

        foreach (array_slice($stores, 0, 3) as $website) {
            storeUpdateSays($website, 'failed', ['reason' => 'fault']);
        }

        expect($rollout->refresh()->status)->toBe(RolloutStatus::Stopped);
        $this->travel(5)->hours();
        storeUpdateAdvance();
        expect(storeUpdateOf($stores[3])->status)->toBe(StoreUpdateStatus::Waiting);

        $url = route('admin.store-updates.change', $rollout->public_id);
        // Confirmed five hours ago is too long ago to set stores working, never to hold them back.
        $this->post($url, ['action' => 'resume'])->assertRedirect(route('password.confirm'));
        expect($rollout->refresh()->status)->toBe(RolloutStatus::Stopped);
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
        $this->post($url, ['action' => 'resume'])->assertSessionHasNoErrors();

        expect($rollout->refresh()->status)->toBe(RolloutStatus::Running)
            ->and(storeUpdateOf($stores[3])->status)->toBe(StoreUpdateStatus::Asked);
    });

    it('can be paused and ended at once, without leaving a store half way', function () {
        [$first, $second] = [storeUpdateStore(), storeUpdateStore()];
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$first, $second]);
        $rollout = StoreRollout::query()->sole();
        storeUpdateCall($first, 'updates', ['version' => '1.1.0']);
        $url = route('admin.store-updates.change', $rollout->public_id);
        $this->post($url, ['action' => 'pause'])->assertSessionHasNoErrors();

        // The one at work is still told what to do; the one that has not begun is not asked.
        Queue::fake();
        $this->travel(2)->minutes();
        storeUpdateAdvance();
        Queue::assertPushed(AskStoreToUpdate::class, 1);
        storeUpdateCall($first, 'updates', ['version' => '1.1.0'])->assertJsonPath('data.action', 'install');

        storeUpdateSays($first, 'updated');
        $this->post($url, ['action' => 'end'])->assertSessionHasNoErrors();

        expect($rollout->refresh()->status)->toBe(RolloutStatus::Cancelled)
            ->and(storeUpdateOf($second)->status)->toBe(StoreUpdateStatus::Skipped)
            ->and(storeUpdateOf($first)->status)->toBe(StoreUpdateStatus::Updated);
        storeUpdateCall($second, 'updates', ['version' => '1.1.0'])->assertExactJson(['data' => null]);
    });

    it('can always be ended, even with a store stuck half way', function () {
        $website = storeUpdateStore();
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);
        storeUpdateSays($website, 'working', ['step' => 'download']);
        $rollout = StoreRollout::query()->sole();

        $this->post(route('admin.store-updates.change', $rollout->public_id), ['action' => 'end'])->assertSessionHasNoErrors();

        expect($rollout->refresh()->status)->toBe(RolloutStatus::Cancelled)
            ->and(storeUpdateOf($website))->status->toBe(StoreUpdateStatus::Skipped)->reason->toBe('ended');
        // The store is told nothing more, and can be sent the version again.
        storeUpdateCall($website, 'updates', ['version' => '1.1.0'])->assertExactJson(['data' => null]);
        storeUpdatePush(StoreRelease::query()->sole(), [$website])->assertSessionHasNoErrors();
    });

    it('takes one store, or all of them, back to what they had', function () {
        [$first, $second] = [storeUpdateStore(), storeUpdateStore()];
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$first, $second]);
        $rollout = StoreRollout::query()->sole();
        storeUpdateSays($first, 'updated');
        storeUpdateSays($second, 'updated');
        expect($rollout->refresh()->status)->toBe(RolloutStatus::Done);

        $one = storeUpdateOf($first);
        $this->post(route('admin.store-updates.store', $one->id), ['action' => 'go_back'])->assertSessionHasNoErrors();
        storeUpdateCall($first, 'updates', ['version' => '1.2.0'])->assertJsonPath('data', ['action' => 'rollback', 'version' => '1.1.0']);
        storeUpdateCall($first, 'updates/report', body: ['version' => '1.1.0', 'state' => 'rolled_back', 'reason' => 'asked'])->assertOk();
        expect($one->refresh())->status->toBe(StoreUpdateStatus::RolledBack)->reason->toBe('asked')
            // Going back on request is not trouble.
            ->and($rollout->refresh()->status)->toBe(RolloutStatus::Done);

        $this->post(route('admin.store-updates.change', $rollout->public_id), ['action' => 'go_back'])->assertSessionHasNoErrors();
        expect($rollout->refresh()->status)->toBe(RolloutStatus::GoingBack);

        storeUpdateCall($second, 'updates', ['version' => '1.2.0'])->assertJsonPath('data.action', 'rollback');
        storeUpdateCall($second, 'updates/report', body: ['version' => '1.1.0', 'state' => 'rolled_back', 'reason' => 'asked']);

        expect($rollout->refresh()->status)->toBe(RolloutStatus::WentBack);
    });

    it('tries a store again as a new try', function () {
        $website = storeUpdateStore();
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);
        storeUpdateSays($website, 'failed', ['reason' => 'fault']);
        $update = storeUpdateOf($website);
        $this->post(route('admin.store-updates.store', $update->id), ['action' => 'try_again'])->assertSessionHasNoErrors();

        expect($update->refresh())->attempt->toBe(2)->reason->toBeNull()->status->toBe(StoreUpdateStatus::Asked);
        storeUpdateCall($website, 'updates/report', body: ['version' => '1.1.0', 'target' => '1.2.0', 'attempt' => $update->id.'-1', 'state' => 'failed']);
        expect($update->refresh()->status)->toBe(StoreUpdateStatus::Asked);
    });

    it('keeps what a store said when it stopped before it knew which try it was on', function () {
        $website = storeUpdateStore();
        storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);
        $update = storeUpdateOf($website);

        // An earlier try's leftovers name another version, or none at all.
        storeUpdateCall($website, 'updates/report', body: ['version' => '1.1.0', 'target' => '1.0.9', 'attempt' => '3-1', 'state' => 'manual', 'reason' => 'php_extension', 'detail' => 'sodium'])->assertOk();

        expect($update->refresh())
            ->status->toBe(StoreUpdateStatus::Asked)
            ->detail->toBe('The store stopped (manual, php_extension): sodium');

        // Nothing is kept from a report that is not a stop.
        storeUpdateCall($website, 'updates/report', body: ['version' => '1.1.0', 'state' => 'working', 'step' => 'check'])->assertOk();
        expect($update->refresh()->detail)->toBe('The store stopped (manual, php_extension): sodium');
    });
});

describe('releasing a version', function () {
    it('is refused until the version has worked somewhere', function () {
        $release = storeUpdateArrive('1.2.0');
        storeUpdateStore();

        storeUpdateRelease($release)->assertSessionHasErrors('action');
        expect($release->refresh()->released_at)->toBeNull();
    });

    it('updates every store that updates by itself, one by one, and offers it to the rest', function () {
        $release = storeUpdateArrive('1.2.0');
        [$test, $first, $second, $manual, $without] = [storeUpdateStore(auto: false), storeUpdateStore(), storeUpdateStore(), storeUpdateStore(auto: false), storeUpdateStore(null)];
        storeUpdatePush($release, [$test]);
        storeUpdateSays($test, 'updated');

        storeUpdateRelease($release)->assertSessionHasNoErrors()->assertInertiaFlash('toast.type', 'success');

        $rollout = StoreRollout::query()->where('kind', StoreRollout::RELEASE)->sole();
        expect($release->refresh())->released_at->not->toBeNull()->released_by->toBe($this->admin->id)
            ->and($rollout->updates()->pluck('website_id')->sort()->values()->all())->toBe([$first->id, $second->id])
            ->and(storeUpdateOf($first)->status)->toBe(StoreUpdateStatus::Asked)
            ->and(storeUpdateOf($second)->status)->toBe(StoreUpdateStatus::Waiting)
            ->and(storeUpdateOf($manual))->toBeNull()
            ->and(storeUpdateOf($without))->toBeNull()
            ->and(AuditLog::query()->where('action', 'store_update.released')->count())->toBe(1);

        // The partner who chose to update by hand sees it offered, on the
        // store's status page (2026-12-21: the Banij Link is staff's).
        $this->actingAs($manual->businessAccount->owner)->get(route('websites.section', ['website' => $manual->public_id, 'section' => 'storefront-update']))->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('store_version.version', '1.1.0')->where('store_version.newest.version', '1.2.0')
                ->where('store_version.update_available', true)->where('store_version.can_update', true)
                ->where('store_version.auto_update', false));

        storeUpdateSays($first, 'updated');
        expect(storeUpdateOf($second)->status)->toBe(StoreUpdateStatus::Asked);
        storeUpdateSays($second, 'failed', ['reason' => 'fault']);
        expect($rollout->refresh()->status)->toBe(RolloutStatus::Done);

        // A store that had its go is never put in again by itself.
        app(AdvanceStoreRollout::class)->tick();
        expect(StoreUpdate::query()->where('website_id', $second->id)->count())->toBe(1);

        // Turned on, a store that is behind joins straight away.
        $this->actingAs($this->admin)->post(route('admin.store-updates.auto-update'), ['enabled' => true, 'websites' => [$manual->public_id]])->assertSessionHasNoErrors();
        expect($manual->refresh()->store_auto_update)->toBeTrue()
            ->and(storeUpdateOf($manual))->status->toBe(StoreUpdateStatus::Asked)
            ->and(storeUpdateOf($manual)->rollout->kind)->toBe(StoreRollout::RELEASE);
    });

    it('picks up a store that comes along later, at the scheduler\'s next look', function () {
        storeUpdateReleased();
        $late = storeUpdateStore();

        app(AdvanceStoreRollout::class)->tick();

        expect(storeUpdateOf($late)->status)->toBe(StoreUpdateStatus::Asked)
            ->and(Cache::get(AdvanceStoreRollout::SCHEDULER_SEEN))->not->toBeNull();
    });

    it('is taken back when its sending is ended', function () {
        $release = storeUpdateArrive('1.2.0');
        [$test, $auto, $manual] = [storeUpdateStore(auto: false), storeUpdateStore(), storeUpdateStore(auto: false)];
        storeUpdatePush($release, [$test]);
        storeUpdateSays($test, 'updated');
        storeUpdateRelease($release);
        storeUpdateRelease($release)->assertSessionHasErrors('action');

        $rollout = StoreRollout::query()->where('kind', StoreRollout::RELEASE)->sole();
        $this->post(route('admin.store-updates.change', $rollout->public_id), ['action' => 'end'])->assertSessionHasNoErrors();

        expect($release->refresh()->released_at)->toBeNull()
            ->and(storeUpdateOf($auto)->status)->toBe(StoreUpdateStatus::Skipped);
        $this->actingAs($manual->businessAccount->owner)->post(route('websites.store-update', $manual->public_id))->assertSessionHasErrors('store_update');

        // Nothing goes in by itself while it is not released.
        app(AdvanceStoreRollout::class)->tick();
        expect(StoreUpdate::query()->whereIn('status', [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked])->count())->toBe(0);
    });
});

describe('a partner and their own store', function () {
    it('updates to the released version now, without waiting behind other stores', function () {
        $release = storeUpdateArrive('1.2.0');
        $mine = storeUpdateStore(auto: false);
        $owner = $mine->businessAccount->owner;

        // Nothing released yet: a version being tried is never offered.
        $this->actingAs($owner)->post(route('websites.store-update', $mine->public_id))->assertSessionHasErrors('store_update');

        [$test, $busy, $waiting] = [storeUpdateStore(auto: false), storeUpdateStore(auto: false), storeUpdateStore(auto: false)];
        storeUpdatePush($release, [$test]);
        storeUpdateSays($test, 'updated');
        storeUpdateRelease($release);
        storeUpdatePush($release, [$busy, $waiting]);
        expect(storeUpdateOf($waiting)->status)->toBe(StoreUpdateStatus::Waiting);

        $this->actingAs($owner)->post(route('websites.store-update', $mine->public_id))->assertSessionHasNoErrors()->assertInertiaFlash('toast.type', 'success');

        expect(storeUpdateOf($mine))->status->toBe(StoreUpdateStatus::Asked)
            ->and(storeUpdateOf($mine)->rollout->kind)->toBe(StoreRollout::PARTNER)
            ->and(AuditLog::query()->where('action', 'store_update.partner_update')->where('actor_id', $owner->id)->count())->toBe(1);

        $this->post(route('websites.store-update', $mine->public_id))->assertSessionHasErrors('store_update');

        // Its trouble does not stop anybody else.
        storeUpdateSays($mine, 'failed', ['reason' => 'fault']);
        expect(storeUpdateOf($mine)->rollout->status)->toBe(RolloutStatus::Done);
    });

    it('is refused for a store that has it, and for somebody else\'s store', function () {
        storeUpdateReleased();
        $mine = storeUpdateStore('1.2.0');
        $theirs = storeUpdateStore();

        $this->actingAs($mine->businessAccount->owner)->post(route('websites.store-update', $mine->public_id))->assertSessionHasErrors('store_update');
        $this->post(route('websites.store-update', $theirs->public_id))->assertNotFound();
        $this->put(route('websites.store-update.auto', $theirs->public_id), ['enabled' => false])->assertNotFound();

        expect(storeUpdateOf($theirs))->toBeNull()->and($theirs->refresh()->store_auto_update)->toBeTrue();
    });

    it('chooses whether new versions go in by themselves', function () {
        $mine = storeUpdateStore();
        $owner = $mine->businessAccount->owner;

        $this->actingAs($owner)->put(route('websites.store-update.auto', $mine->public_id), ['enabled' => false])->assertSessionHasNoErrors();
        expect($mine->refresh()->store_auto_update)->toBeFalse()
            ->and(AuditLog::query()->where('action', 'store_update.auto_off')->count())->toBe(1);

        storeUpdateReleased();
        expect(storeUpdateOf($mine))->toBeNull();

        $this->actingAs($owner)->put(route('websites.store-update.auto', $mine->public_id), ['enabled' => true])->assertSessionHasNoErrors();
        expect($mine->refresh()->store_auto_update)->toBeTrue()
            ->and(storeUpdateOf($mine)->status)->toBe(StoreUpdateStatus::Asked);
    });

    it('may ask only so often', function () {
        $mine = storeUpdateStore();
        $this->actingAs($mine->businessAccount->owner);

        foreach (range(1, (int) config('store_updates.partner_per_hour')) as $try) {
            $this->post(route('websites.store-update', $mine->public_id))->assertRedirect();
        }

        $this->post(route('websites.store-update', $mine->public_id))->assertTooManyRequests();
    });
});

it('never hands out a version that was taken back', function () {
    $release = storeUpdateArrive('1.2.0');
    $website = storeUpdateStore();
    storeUpdatePush($release, [$website]);
    $rollout = StoreRollout::query()->sole();
    $withdraw = route('admin.store-updates.withdraw', $release->public_id);
    $this->post($withdraw)->assertSessionHasErrors('action');

    $this->post(route('admin.store-updates.change', $rollout->public_id), ['action' => 'end'])->assertSessionHasNoErrors();
    $this->post($withdraw)->assertSessionHasNoErrors();
    storeUpdatePush($release, [$website])->assertSessionHasErrors('action');

    // Even if a row were left over.
    $rollout->forceFill(['status' => RolloutStatus::Running])->save();
    $rollout->updates()->update(['status' => StoreUpdateStatus::Asked, 'finished_at' => null]);
    expect(app(HearFromStore::class)->current($website))->toBeNull();
});

describe('the page', function () {
    it('shows staff the stores and versions, and only the Super Admin the buttons', function () {
        $release = storeUpdateArrive('1.2.0');
        $website = storeUpdateStore();
        storeUpdateStore(null);
        storeUpdateStore('1.2.0', auto: false);
        $url = route('admin.store-updates.index');

        $this->actingAs($this->admin)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/store-updates/index', false)
            ->where('set_up', true)->where('newest.version', '1.2.0')->where('newest.tried', true)
            ->where('newest.behind', 1)->where('newest.auto', 1)->where('newest.can_release', true)->where('released', null)
            ->where('rollouts.open', [])
            ->where('counts', ['stores' => 3, 'current' => 1, 'behind' => 1, 'without_updater' => 1, 'auto_off' => 1])
            ->has('stores.data', 3)->where('can.manage', true)
            // What was signed stays off the page.
            ->missing('newest.manifest'));

        storeUpdatePush($release, [$website]);
        storeUpdateSays($website, 'skipped', ['reason' => 'changed_files', 'detail' => 'app/Mine.php']);
        $this->get($url.'?show=trouble')->assertInertia(fn (Assert $page) => $page
            ->has('stores.data', 1)->where('stores.data.0.update.reason', __('store_updates.reasons.changed_files'))
            ->where('stores.data.0.update.can_try_again', true)->where('stores.data.0.update.kind', 'push')
            ->has('rollouts.recent', 1));
        $this->get($url.'?show=auto_off')->assertInertia(fn (Assert $page) => $page->has('stores.data', 1));

        $this->actingAs(testPlatformStaff(PlatformRole::Admin))->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.manage', false));
        $this->actingAs($website->businessAccount->owner)->get($url)->assertForbidden();
    });

    it('says when the scheduler or the queue worker is not doing its part', function () {
        $this->mock(HostResolver::class)->shouldReceive('resolve')->andReturn(['93.184.216.34']);
        Http::fake(['*' => Http::response(['version' => '1.1.0'], 202)]);
        storeUpdatePush(storeUpdateArrive('1.2.0'), [storeUpdateStore()]);
        $url = route('admin.store-updates.index');

        $this->actingAs($this->admin)->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('health.scheduler_quiet', false)->where('health.worker_quiet', false));

        $this->travel(5)->minutes();
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('health.scheduler_quiet', true)->where('health.worker_quiet', true));

        app(AdvanceStoreRollout::class)->tick();
        app(AskStore::class)->handle(StoreUpdate::query()->sole());
        $this->get($url)->assertInertia(fn (Assert $page) => $page
            ->where('health.scheduler_quiet', false)->where('health.worker_quiet', false)->whereType('health.worker_seen', 'string'));
    });

    it('lets only the Super Admin switch automatic updates for stores', function () {
        $website = storeUpdateStore();
        $url = route('admin.store-updates.auto-update');

        $this->actingAs(testPlatformStaff(PlatformRole::Admin))->post($url, ['enabled' => false, 'websites' => [$website->public_id]])->assertForbidden();
        $this->actingAs($this->admin)->post($url, ['enabled' => false, 'websites' => [$website->public_id]])->assertSessionHasNoErrors();

        expect($website->refresh()->store_auto_update)->toBeFalse();
    });
});

it('says on the command line where store updates stand', function () {
    $website = storeUpdateStore();
    storeUpdatePush(storeUpdateArrive('1.2.0'), [$website]);

    $this->artisan('store-updates:status')
        ->expectsOutputToContain('Store updates are asked on queue')
        ->expectsOutputToContain($website->name)
        ->assertSuccessful();
});
