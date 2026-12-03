<?php

use App\Domain\Website\Enums\CredentialScope;
use App\Domain\Website\Enums\WebsiteTheme;
use App\Domain\Website\Models\Website;
use App\Domain\Website\WebsiteAbout;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * A shop's About text: written in the rich-text editor, cleaned, and given to a
 * storefront both formatted (new) and as plain words (what older ones read).
 */
beforeEach(function () {
    $this->website = Website::factory()->forAccount(websiteTestAccount())->active()->create(['about' => null]);

    $this->saveAbout = fn (?string $about) => $this->actingAs($this->website->businessAccount->owner)
        ->put(route('websites.settings.update', $this->website->public_id), [
            'name' => $this->website->name,
            'about' => $about,
            'theme' => WebsiteTheme::Classic->value,
            'primary_color' => '#111111',
            'secondary_color' => '#f97316',
        ])
        ->assertSessionHasNoErrors();

    $this->branding = function (): array {
        [$credential, $secret] = storefrontCredential($this->website, [CredentialScope::CatalogRead]);

        return storefrontCall($credential, $secret, 'site')->assertOk()->json('data');
    };
});

it('keeps the formatting, removes anything unsafe, and gives older storefronts the words alone', function () {
    ($this->saveAbout)('<h2>Our story</h2><p>Made in <strong>Mirpur</strong>.<script>alert(1)</script></p><ul><li onclick="x()">Cotton</li></ul>');

    $site = ($this->branding)();

    expect($site['branding']['about_html'])
        ->toContain('<h2>Our story</h2>')
        ->toContain('<strong>Mirpur</strong>')
        ->not->toContain('script')
        ->not->toContain('onclick')
        ->and($site['branding']['about'])
        ->toContain('Our story')
        ->toContain('Made in Mirpur.')
        ->not->toContain('<')
        ->and($site['pages']['about'])->toBe($site['branding']['about']);

    $this->actingAs($this->website->businessAccount->owner)
        ->get(route('websites.settings.edit', $this->website->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('website.about', $this->website->refresh()->about));
});

it('shows text typed before the editor exactly as it was, in both forms', function () {
    $this->website->forceFill(['about' => "A small shop.\n\nPrices < others & fair."])->save();

    $site = ($this->branding)();

    expect($site['branding']['about'])->toBe("A small shop.\n\nPrices < others & fair.")
        ->and($site['branding']['about_html'])->toContain('<p>A small shop.</p>')->toContain('&lt; others &amp; fair');
});

it('saves an emptied editor as nothing', function () {
    ($this->saveAbout)('<p>Something</p>');
    ($this->saveAbout)('<p><br></p>');

    expect($this->website->refresh()->about)->toBeNull();

    $site = ($this->branding)();
    expect($site['branding']['about'])->toBeNull()->and($site['branding']['about_html'])->toBeNull();
});

it('keeps the formatting when an older app sends the same words back', function () {
    $stored = '<h2>Our story</h2><p>Made in <strong>Mirpur</strong>.</p>';

    expect(WebsiteAbout::fromText(WebsiteAbout::text($stored), $stored))->toBe($stored)
        ->and(WebsiteAbout::fromText('New words', $stored))->toBe('<p>New words</p>')
        ->and(WebsiteAbout::fromText('', $stored))->toBeNull();
});
