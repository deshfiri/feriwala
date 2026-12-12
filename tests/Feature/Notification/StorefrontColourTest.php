<?php

use App\Domain\Notification\Website\StorefrontMailBrand;
use App\Domain\Website\Models\Website;
use App\Domain\Website\StorefrontColour;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/*
 * A storefront's emails wear the colour its own pages do (D68): the colour the
 * Partner picked, else — when it is still the untouched default — the main
 * colour of the shop's logo, as the storefront itself works it out.
 */

beforeEach(function () {
    Storage::fake('public');
    Cache::flush();
    $this->account = websiteTestAccount();
});

/** A solid-colour PNG logo, saved where the website keeps its images. */
function storefrontColourLogo(Website $website, array $rgb): void
{
    $image = imagecreatetruecolor(40, 20);
    $white = imagecolorallocate($image, 255, 255, 255);
    $ink = imagecolorallocate($image, ...$rgb);

    if ($white === false || $ink === false) {
        throw new RuntimeException('No colour.');
    }

    imagefill($image, 0, 0, $white);
    imagefilledrectangle($image, 5, 3, 34, 16, $ink);

    ob_start();
    imagepng($image);
    $bytes = (string) ob_get_clean();

    $path = "websites/{$website->public_id}/logo.png";
    Storage::disk('public')->put($path, $bytes);
    $website->forceFill(['logo_path' => $path])->save();
}

it('uses the colour the Partner picked', function () {
    $website = Website::factory()->forAccount($this->account)->active()->create(['primary_color' => '#7c3aed']);

    expect(app(StorefrontColour::class)->primaryFor($website))->toBe('#7c3aed');
});

it('takes the logo\'s colour while the picked colour is still the untouched default', function () {
    $website = Website::factory()->forAccount($this->account)->active()->create(['primary_color' => '#111111']);
    storefrontColourLogo($website, [84, 64, 160]);

    $colour = app(StorefrontColour::class)->primaryFor($website->refresh());

    // The logo's purple, not black and not the white behind it.
    [$r, $g, $b] = sscanf($colour, '#%02x%02x%02x');
    expect($b)->toBeGreaterThan($r)->toBeGreaterThan($g)
        ->and($colour)->not->toBe('#111111');
});

it('falls back to the storefront\'s own default with no colour and no logo', function () {
    $website = Website::factory()->forAccount($this->account)->active()->create(['primary_color' => '#111111', 'logo_path' => null]);

    expect(app(StorefrontColour::class)->primaryFor($website))->toBe(StorefrontColour::DEFAULT_PRIMARY);
});

it('writes dark text on a light brand colour and white on a dark one', function () {
    expect(StorefrontColour::textOn('#facc15'))->toBe('#111827')
        ->and(StorefrontColour::textOn('#4c1d95'))->toBe('#ffffff');
});

it('hands the email the shop\'s colour and the text colour to write on it', function () {
    $website = Website::factory()->forAccount($this->account)->active()->create(['primary_color' => '#0ea5e9']);

    $brand = app(StorefrontMailBrand::class)->for($website);

    expect($brand['color'])->toBe('#0ea5e9')
        ->and($brand['on_color'])->toBeIn(['#ffffff', '#111827']);
});
