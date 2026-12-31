<?php

use App\Domain\Notification\MailFonts;
use App\Notifications\Website\StorefrontVerificationCode;
use App\Support\Localization\Locale;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;

/*
 * Every email is set in the two faces of the Banij software: Bangla in Li Ador
 * Noirrit and English in Poppins, whatever the email's language (D157), with
 * fallbacks for the mail apps that load no web font.
 */

function banglaMailFontBanijEmail(string $locale): string
{
    app()->setLocale($locale);

    return (string) (new MailMessage)
        ->subject('Order')
        ->greeting('নমস্কার')
        ->line('আপনার অর্ডার নিশ্চিত হয়েছে।')
        ->render();
}

function banglaMailFontShopEmail(Locale $language): string
{
    return (string) (new StorefrontVerificationCode('mail', 'Nasrin Fashion', '482913', 10, 1, 1, $language, 'request-1'))
        ->toMail(new AnonymousNotifiable)
        ->render();
}

test('a Bangla email from Banij is set in Li Ador Noirrit, loaded where the mail app can', function () {
    $html = banglaMailFontBanijEmail('bn');

    // Every element, inlined: the app's Bangla face first, then the fallbacks.
    expect($html)->toContain('font-family: '.MailFonts::BANGLA)
        ->and(MailFonts::BANGLA)->toStartWith("'Li Ador Noirrit', 'Poppins', -apple-system")
        ->toContain("'Noto Sans Bengali', 'Hind Siliguri', 'Kohinoor Bangla', 'Nirmala UI', Vrinda, sans-serif");

    // The face, out of Outlook's sight, from the address that sends it as a font.
    expect($html)->toContain("@media screen {\n@font-face { font-family: 'Poppins';")
        ->toContain("@font-face { font-family: 'Li Ador Noirrit'; src: url('".route('email-fonts.show', 'regular')."')")
        ->toContain(route('email-fonts.show', 'bold'))
        ->toContain('unicode-range: '.MailFonts::BANGLA_RANGE)
        // Outlook on Windows gets faces it has.
        ->toContain('<!--[if mso]><style>'.MailFonts::ELEMENTS.' { font-family: '.MailFonts::OUTLOOK_BANGLA.' !important; }');
});

test('an English email from Banij is set in Poppins, with Li Ador Noirrit for any Bangla in it (D157)', function () {
    $html = banglaMailFontBanijEmail('en');

    expect($html)->toContain('font-family: '.MailFonts::ENGLISH)
        ->and(MailFonts::ENGLISH)->toStartWith("'Poppins', 'Li Ador Noirrit', -apple-system")
        ->and($html)->toContain("@font-face { font-family: 'Poppins'; src: url('".route('email-fonts.poppins', 'regular')."')")
        ->toContain("@font-face { font-family: 'Li Ador Noirrit'; src: url('".route('email-fonts.show', 'regular')."')")
        ->toContain('<!--[if mso]><style>'.MailFonts::ELEMENTS.' { font-family: '.MailFonts::OUTLOOK_ENGLISH.' !important; }');
});

test('Poppins is sent as a font any mail app may load, without a session', function () {
    $response = $this->get(route('email-fonts.poppins', 'regular'))
        ->assertOk()
        ->assertHeader('Content-Type', 'font/woff2')
        ->assertHeader('Access-Control-Allow-Origin', '*');

    expect($response->headers->getCookies())->toBe([]);

    $this->get('/email-fonts/poppins/heavy')->assertNotFound();
});

test('a partner shop\'s emails are set in the same two faces, the code to type in included', function () {
    $bangla = banglaMailFontShopEmail(Locale::Bangla);
    $english = banglaMailFontShopEmail(Locale::English);

    expect($bangla)->toContain('<html lang="bn">')
        ->toContain(e(MailFonts::BANGLA))
        ->toContain(route('email-fonts.show', 'regular'))
        ->and($english)->toContain(e(MailFonts::ENGLISH))
        ->toContain(route('email-fonts.show', 'regular'))
        ->and($bangla.$english)->not->toContain('monospace');
});

test('nothing inside an email can bring a face of its own', function (string $locale, string $stack) {
    $forced = '@media screen {'."\n".MailFonts::ELEMENTS.' { font-family: '.$stack.' !important; }';

    expect(banglaMailFontBanijEmail($locale))->toContain($forced)
        ->and(banglaMailFontShopEmail(Locale::from($locale)))->toContain($forced);
})->with([
    'Bangla' => ['bn', MailFonts::BANGLA],
    'English' => ['en', MailFonts::ENGLISH],
]);

test('the email font is sent as a font any mail app may load, without a session', function () {
    $response = $this->get(route('email-fonts.show', 'regular'))
        ->assertOk()
        ->assertHeader('Content-Type', 'font/ttf')
        ->assertHeader('Access-Control-Allow-Origin', '*');

    expect($response->headers->getCookies())->toBe([])
        ->and($response->headers->get('Cache-Control'))->toContain('public');

    $this->get('/email-fonts/li-ador-noirrit/light')->assertNotFound();
});

test('the line under the button is in the email\'s language', function (string $locale, string $button, string $line) {
    app()->setLocale($locale);

    $text = html_entity_decode(strip_tags((string) (new MailMessage)->line('x')->action($button, 'https://hub.banij.co/orders')->render()));

    expect(preg_replace('/\s+/u', ' ', $text))->toContain($line)
        ->not->toContain("If you're having trouble");
})->with([
    'Bangla' => ['bn', 'অর্ডার দেখুন', '"অর্ডার দেখুন" বোতামটি কাজ না করলে এই লিংকটি কপি করে আপনার ব্রাউজারে পেস্ট করুন:'],
    'English' => ['en', 'View order', 'If the "View order" button does not work, copy and paste this link into your web browser:'],
]);
