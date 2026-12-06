<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\SmsEventSwitch;
use App\Domain\Website\Api\StorefrontError;
use App\Domain\Website\LocalAddress;
use App\Domain\Website\Models\Website;
use App\Notifications\Website\StorefrontContactMessage;
use App\Notifications\Website\StorefrontPasswordReset;
use App\Support\Localization\Locale;
use App\Support\Localization\MobileNumber;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Email and SMS a partner website sends through the ERP rather than through a
 * mail server and SMS gateway of its own.
 *
 * **Only messages of a known kind, never free text to anyone.** A storefront
 * credential is not a mail relay:
 *
 *   - `password_reset` goes to the one customer who asked, by email or by SMS,
 *     and its link must point at this website's own address;
 *   - `contact_message` is kept in Banij for the shop to read, and emailed to
 *     the shop's recorded contact email (nowhere else) when it has one, with
 *     the customer as the reply-to.
 *
 * Each recipient has a small hourly budget, so a script behind a stolen
 * credential cannot use the platform's SMS balance or mail reputation.
 * Delivery is queued; 202 means accepted, not delivered.
 */
class MessageController extends StorefrontController
{
    /** Messages one recipient may be sent by one website in an hour. */
    public const PER_RECIPIENT_PER_HOUR = 5;

    /** Contact-form messages one website may forward in an hour. */
    public const CONTACT_PER_HOUR = 30;

    public function __construct(
        protected MobileNumber $mobiles,
        protected SmsEventSwitch $smsEvents,
        protected RateLimiter $limiter,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $website = $this->website($request);

        $validator = Validator::make($request->all(), [
            'type' => ['required', 'string', 'in:password_reset,contact_message'],
            'locale' => ['nullable', 'string', 'in:en,bn'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($request, $validator->errors()->toArray());
        }

        $locale = Locale::parse($request->string('locale')->toString());

        return $request->input('type') === 'password_reset'
            ? $this->passwordReset($request, $website, $locale)
            : $this->contactMessage($request, $website, $locale);
    }

    protected function passwordReset(Request $request, Website $website, Locale $locale): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'to' => ['required', 'array'],
            'to.email' => ['required_without:to.mobile', 'nullable', 'email', 'max:254'],
            'to.mobile' => ['required_without:to.email', 'nullable', 'string', 'max:32'],
            'name' => ['nullable', 'string', 'max:160'],
            'url' => ['required', 'string', 'url', 'max:600'],
            'expires_minutes' => ['nullable', 'integer', 'min:5', 'max:1440'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($request, $validator->errors()->toArray());
        }

        $url = (string) $request->input('url');

        if (! $this->isOnWebsite($website, $url)) {
            return StorefrontError::respond($request, 422, 'url_not_this_website', 'The link must point at this website\'s own address.');
        }

        $email = $request->input('to.email');

        if (is_string($email) && $email !== '') {
            $channel = 'mail';
            $recipient = mb_strtolower($email);
        } else {
            $mobile = $this->mobiles->normalise((string) $request->input('to.mobile'));

            if ($mobile === null) {
                return StorefrontError::respond($request, 422, 'invalid_mobile_number', 'That mobile number could not be resolved.');
            }

            if (! $this->smsEvents->isSwitchedOn(SmsEvent::StorefrontPasswordReset->value)) {
                return StorefrontError::respond($request, 409, 'channel_unavailable', 'Password reset links by SMS are switched off.');
            }

            $channel = 'sms';
            $recipient = $mobile;
        }

        if (! $this->spend($website, $recipient, self::PER_RECIPIENT_PER_HOUR)) {
            return StorefrontError::respond($request, 429, 'too_many_messages', 'Too many messages to this recipient; try again later.');
        }

        Notification::route($channel, $recipient)->notify(new StorefrontPasswordReset(
            channel: $channel,
            shop: (string) $website->name,
            url: $url,
            minutes: (int) ($request->input('expires_minutes') ?? 60),
            name: $request->filled('name') ? trim((string) $request->input('name')) : null,
            language: $locale,
            requestId: (string) Str::uuid(),
            businessAccountId: (int) $website->business_account_id,
            websiteId: (int) $website->id,
        ));

        return new JsonResponse(['status' => 'accepted', 'channel' => $channel === 'mail' ? 'email' : 'sms'], 202);
    }

    protected function contactMessage(Request $request, Website $website, Locale $locale): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'from' => ['required', 'array'],
            'from.name' => ['required', 'string', 'max:160'],
            'from.email' => ['required', 'email', 'max:254'],
            'from.phone' => ['nullable', 'string', 'max:32'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($request, $validator->errors()->toArray());
        }

        if (! $this->spend($website, 'contact', self::CONTACT_PER_HOUR)) {
            return StorefrontError::respond($request, 429, 'too_many_messages', 'Too many contact messages; try again later.');
        }

        // Kept in Banij, where the shop reads it, whether or not it can be emailed.
        $kept = $website->contactMessages()->create([
            'name' => trim((string) $request->input('from.name')),
            'email' => mb_strtolower((string) $request->input('from.email')),
            'phone' => $request->filled('from.phone') ? trim((string) $request->input('from.phone')) : null,
            'subject' => trim((string) $request->input('subject')),
            'message' => trim((string) $request->input('message')),
        ]);

        $shopEmail = (string) $website->contact_email;
        $emailed = filter_var($shopEmail, FILTER_VALIDATE_EMAIL) !== false;

        if ($emailed) {
            Notification::route('mail', $shopEmail)->notify(new StorefrontContactMessage(
                shop: (string) $website->name,
                name: $kept->name,
                email: $kept->email,
                phone: $kept->phone,
                subject: $kept->subject,
                message: $kept->message,
                language: $locale,
            ));

            $kept->forceFill(['emailed_at' => now()])->save();
        }

        return new JsonResponse(['status' => 'accepted', 'id' => $kept->public_id, 'channel' => $emailed ? 'email' : 'stored'], 202);
    }

    /**
     * Whether a link points at this website: its own domain or Banij
     * subdomain over https, or the local address a developer set.
     */
    protected function isOnWebsite(Website $website, string $url): bool
    {
        $origins = array_filter([
            LocalAddress::originOf($website),
            $website->domain !== null ? 'https://'.$website->domain : null,
            'https://'.$website->subdomain.'.'.config('website.storefront_domain'),
        ]);

        foreach ($origins as $origin) {
            if (str_starts_with(mb_strtolower($url), mb_strtolower(rtrim($origin, '/')).'/')) {
                return true;
            }
        }

        return false;
    }

    protected function spend(Website $website, string $recipient, int $perHour): bool
    {
        $key = 'storefront-messages:'.$website->id.':'.hash('sha256', $recipient);

        if ($this->limiter->tooManyAttempts($key, $perHour)) {
            return false;
        }

        $this->limiter->hit($key, 3600);

        return true;
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     */
    protected function invalid(Request $request, array $errors): JsonResponse
    {
        return StorefrontError::respond($request, 422, 'validation_failed', 'The message could not be read.', ['fields' => $errors]);
    }
}
