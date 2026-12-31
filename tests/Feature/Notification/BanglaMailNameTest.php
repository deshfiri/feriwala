<?php

use App\Domain\Notification\BanijMailBrand;
use App\Domain\Notification\Enums\AnnouncementKind;
use App\Domain\Notification\Enums\AnnouncementPanel;
use App\Domain\Settings\CompanyProfile;
use App\Domain\SupportTicket\SupportNotificationSettings;
use App\Models\User;
use App\Notifications\Announcements\AnnouncementMessage;
use App\Support\Localization\Locale;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Notifications\Messages\MailMessage;

/*
 * In a Bangla email Banij is বণিজ (D101, D157): in the sign-off, the footer and
 * every line that takes its name from Company details.
 */

/** What a reader sees of an email: its words, without markup or styles. */
function banglaMailNameWords(string $html): string
{
    $html = (string) preg_replace('#<(style|head)\b.*?</\1>|<!--.*?-->#su', ' ', $html);

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html))));
}

function banglaMailNameNotification(Locale $language): string
{
    app()->setLocale($language->value);

    return banglaMailNameWords((string) (new AnnouncementMessage(
        'x', AnnouncementPanel::cases()[0], AnnouncementKind::cases()[0], 'mail', 'নোটিশ', '<p>অফিস বন্ধ থাকবে।</p>', null, $language,
    ))->toMail(new User(['name' => 'রহিম']))->render());
}

beforeEach(fn () => config(['app.name' => 'Banij']));

it('signs a Bangla notification বণিজ, with no English letter left in it', function () {
    expect(banglaMailNameNotification(Locale::Bangla))
        ->toContain('শুভেচ্ছান্তে, বণিজ')
        ->toContain('© '.date('Y').' বণিজ. সর্বস্বত্ব সংরক্ষিত।')
        ->not->toMatch('/[A-Za-z]/');
});

it('signs an English one Banij', function () {
    expect(banglaMailNameNotification(Locale::English))->toContain('Banij')->not->toContain('বণিজ');
});

it('does so in every other Bangla email and in the support team\'s signature', function () {
    app()->setLocale('bn');

    expect(banglaMailNameWords((string) (new MailMessage)->greeting('নমস্কার')->line('আপনার আবেদন পেয়েছি।')->render()))
        ->toContain('বণিজ')->not->toContain('Banij')
        ->and(app(SupportNotificationSettings::class)->companySignature())->toContain('বণিজ')->not->toContain('Banij');
});

it('keeps a company registered under another name as it was typed', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(CompanyProfile::class)->update(['legal_name' => 'Winter Technologies Limited', 'trading_name' => 'Banij'], User::factory()->create());
    app()->setLocale('bn');

    expect(app(BanijMailBrand::class)->details())
        ->name->toBe('বণিজ')->legal_name->toBe('Winter Technologies Limited')->trading_as->toBe('বণিজ');
});
