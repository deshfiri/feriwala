<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Support\Localization\InterfaceLines;
use App\Support\Localization\LinesOutsidePage;
use Illuminate\Support\Facades\File;

/*
 * The lines of the interface are sent to a browser once, not with every page
 * (2026-12-18). They were 99% of what each click brought: some 620 KB, built,
 * compressed and sent again for every page anybody opened.
 */

/** A page asked for from within Banij, as Inertia asks for it. */
function clickFor(string $address, ?string $held = null, array $more = [])
{
    return test()->get($address, array_filter([
        'X-Inertia' => 'true',
        'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Except-Once-Props' => $held,
        ...$more,
    ]));
}

it('sends them with the first page, and says what to remember them by', function () {
    $key = InterfaceLines::key('en');

    clickFor(route('login'))
        ->assertOk()
        ->assertJsonPath('props.translations.common.actions.save', __('common.actions.save'))
        ->assertJsonPath("onceProps.{$key}.prop", 'translations');
});

it('leaves them out for a browser that holds them', function () {
    $key = InterfaceLines::key('en');

    $answer = clickFor(route('login'), $key)->assertOk();

    expect($answer->json('props'))->not->toHaveKey('translations')
        ->and($answer->json("onceProps.{$key}.prop"))->toBe('translations')
        ->and(strlen($answer->getContent()))->toBeLessThan(20_000);
});

it('still sends everything else a page shares', function () {
    $answer = clickFor(route('login'), InterfaceLines::key('en'));

    expect($answer->json('props'))->toHaveKeys(['locale', 'branding', 'auth', 'name']);
});

it('sends them again in another language', function () {
    $answer = clickFor(route('login'), InterfaceLines::key('en'), ['Accept-Language' => 'bn'])->assertOk();

    expect($answer->json('props.locale.current'))->toBe('bn')
        ->and($answer->json('props.translations.common.actions.save'))->toBe(trans('common.actions.save', [], 'bn'))
        ->and($answer->json('onceProps'))->toHaveKey(InterfaceLines::key('bn'));
});

/*
 * A page loaded afresh carries the address of its lines, not the lines
 * (LinesOutsidePage, 2026-12-25): they were 96% of it, 205 KB on the wire
 * before a slow phone could draw anything.
 */
function freshPageData(string $html): array
{
    preg_match('/<script data-page="app" type="application\/json">(.*?)<\/script>/s', $html, $found);

    return json_decode($found[1] ?? '{}', true);
}

it('keeps text in the page from ending its script early', function () {
    $user = User::factory()->create(['name' => 'Rahim <!--<script> </script>']);

    $html = $this->actingAs($user)->get(route('profile.edit'))->assertOk()->getContent();

    preg_match('/<script data-page="app" type="application\/json">(.*?)<\/script>/s', $html, $found);

    expect($found[1] ?? '')->not->toContain('<!--')
        ->and(freshPageData($html)['props']['auth']['user']['name'] ?? null)->toBe('Rahim <!--<script> </script>');
});

it('gives a page loaded afresh the address of its lines, which its head starts fetching', function () {
    $key = InterfaceLines::key('en');
    $address = "/interface-lines/{$key}";

    $html = $this->get(route('login'))->assertOk()->getContent();
    $page = freshPageData($html);

    expect($page['props']['translations'])->toBe($address)
        ->and($page['onceProps'][$key]['prop'])->toBe('translations')
        ->and($html)->toContain("<link rel=\"preload\" href=\"{$address}\" as=\"fetch\" crossorigin=\"anonymous\"")
        ->and($html)->not->toContain(json_encode(__('common.actions.save')))
        ->and(strlen($html))->toBeLessThan(150_000);
});

it('serves the lines at that address, kept by a browser for a year, with no session', function () {
    $answer = $this->get('/interface-lines/'.InterfaceLines::key('bn'))->assertOk();

    expect($answer->json('common.actions.save'))->toBe(trans('common.actions.save', [], 'bn'))
        ->and($answer->headers->get('Cache-Control'))->toContain('max-age=31536000')
        ->and($answer->headers->get('Cache-Control'))->toContain('immutable')
        ->and($answer->headers->getCookies())->toBe([]);
});

it('answers an address of lines that are no longer today’s with nothing', function () {
    $this->get('/interface-lines/translations-en-0000000000000000')->assertNotFound();
    $this->get('/interface-lines/translations-xx-'.substr(InterfaceLines::key('en'), -16))->assertNotFound();
});

it('carries them in the page again when a browser could not fetch them', function () {
    $html = $this->withUnencryptedCookie(LinesOutsidePage::INLINE_COOKIE, 'inline')
        ->get(route('login'))
        ->assertOk()
        ->getContent();

    expect(freshPageData($html)['props']['translations']['common']['actions']['save'])->toBe(__('common.actions.save'))
        ->and($html)->not->toContain('rel="preload" href="/interface-lines/');
});

it('is remembered under another name as soon as a line changes', function () {
    $lang = sys_get_temp_dir().'/banij-lines-'.uniqid();
    File::ensureDirectoryExists("{$lang}/en");
    File::ensureDirectoryExists("{$lang}/bn");
    File::put("{$lang}/en/common.php", "<?php return ['save' => 'Save'];");
    File::put("{$lang}/bn/common.php", "<?php return ['save' => 'সংরক্ষণ'];");
    app()->useLangPath($lang);

    try {
        $english = InterfaceLines::key('en');
        $bangla = InterfaceLines::key('bn');

        expect($english)->toBe(InterfaceLines::key('en'))->not->toBe($bangla);

        // Bangla falls back on English, so a change there is a change for both.
        File::put("{$lang}/en/common.php", "<?php return ['save' => 'Save changes'];");
        clearstatcache();

        expect(InterfaceLines::key('en'))->not->toBe($english)
            ->and(InterfaceLines::key('bn'))->not->toBe($bangla);
    } finally {
        File::deleteDirectory($lang);
    }
});
