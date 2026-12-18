<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\Localization\InterfaceLines;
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

it('carries them in a page loaded afresh', function () {
    $this->get(route('login'))
        ->assertOk()
        ->assertSee(json_encode(__('common.actions.save')), false);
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
