<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Concerns\ScopesWebsiteRoutes;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Billing\StorefrontPaymentHub;
use App\Domain\Notification\Website\WebsiteNotificationSettings;
use App\Domain\Order\WebsiteCheckoutRules;
use App\Domain\Website\Actions\AnnounceWebsiteUpdated;
use App\Domain\Website\Actions\ManageWebsiteBranding;
use App\Domain\Website\Actions\ManageWebsiteSlides;
use App\Domain\Website\Actions\SetWebsiteSmsVerification;
use App\Domain\Website\BannerLink;
use App\Domain\Website\CheckoutVerification;
use App\Domain\Website\Enums\WebsiteTheme;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Queries\WebsiteHomeSettings;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Domain\Website\SocialLinks;
use App\Domain\Website\WebsiteAbout;
use App\Domain\Website\WebsiteImageStore;
use App\Domain\Website\WebsiteSections;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Managing a storefront from the ERP (§16.3, P5-12, P5-14).
 *
 * The list §16.3 gives and nothing more: website information, logo, banner,
 * contact details, colours, basic branding and the theme. **There is no route
 * here that creates a product**, and that is the point rather than an
 * omission — §16.3 says a partner cannot create products through website
 * management, so the surface does not exist to be permitted (P5-14). Products
 * are selected from the central catalogue on their own screens.
 *
 * Self-scoped like every other website route: the website is found among this
 * account's or not at all.
 */
class WebsiteSettingsController extends Controller
{
    use ResolvesBusinessAccount, ScopesWebsiteRoutes;

    public function __construct(
        protected WebsiteOverview $overview,
        protected WebsiteImageStore $images,
        protected CheckoutVerification $verification,
    ) {}

    public function edit(Request $request, string $website): Response|RedirectResponse
    {
        // The older `?section=` address moves to the part's own.
        if ($request->route('section') === null && WebsiteSections::isSetting($old = $request->query('section'))) {
            return to_route($this->named('websites.settings.section'), ['website' => $website, 'section' => $old], 301);
        }

        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        return Inertia::render('websites/settings', [
            'scope' => $this->scope(),
            'website' => $this->overview->detail($record),
            'themes' => array_map(fn (WebsiteTheme $theme) => [
                'value' => $theme->value,
                'label' => __('website.themes.'.$theme->value),
            ], WebsiteTheme::cases()),
            'social_networks' => SocialLinks::NETWORKS,
            'image_limits' => [
                'max_bytes' => WebsiteImageStore::MAX_BYTES,
                'accepted' => WebsiteImageStore::ACCEPTED_MIME_TYPES,
            ],
            // The home page's sections and the product labels (D52), and product
            // search for a section, evaluated only while the partner is picking.
            'home' => app(WebsiteHomeSettings::class)->present($record),
            'home_product_matches' => Inertia::optional(fn () => app(WebsiteHomeSettings::class)
                ->productMatches($record, $request->string('home_search')->toString())),
            'slide_limit' => ManageWebsiteSlides::MAX_SLIDES,
            'slide_size' => ['width' => ManageWebsiteSlides::WIDTH, 'height' => ManageWebsiteSlides::HEIGHT],
            // What the shop tells its customers (D42). Not `notifications`: that
            // name is shared with every page, for the bell in the top bar.
            'customer_notifications' => app(WebsiteNotificationSettings::class)->present($record),
            // Online payment at this shop's checkout (D41): its own switch, and
            // whether Banij can take a payment at all right now.
            'online_payment' => [
                'enabled' => app(StorefrontPaymentHub::class)->onlineEnabledFor($record),
                'available' => app(WebsiteCheckoutRules::class)->canTakeOnline(Currency::BDT),
            ],
            // Who covers the payment gateway fee on online orders (D54), and its rate.
            'gateway_fee' => [
                'customer_pays' => PaymentGatewayFee::customerPays($record),
                'percent' => app(PaymentGatewayFee::class)->percent(),
                'example' => app(PaymentGatewayFee::class)->examples()['order'],
            ],
            // The customer's SMS code at checkout: this shop's own choice, and
            // whether the platform's policy overrides it.
            'sms_verification' => [
                'enabled' => $record->sms_verification_enabled,
                'locked' => $this->verification->lockedFor($record),
                'disabled_by_platform' => $this->verification->disabledByPlatform(),
                'effective' => $this->verification->requiredFor($record),
            ],
        ]);
    }

    /**
     * Whether this storefront's cash-on-delivery customers confirm with an SMS code.
     */
    public function updateSmsVerification(Request $request, string $website, SetWebsiteSmsVerification $verification): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $this->attempt(fn () => $verification->handle($record, $this->person($request), (bool) $validated['enabled']));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.sms_verification_saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    public function update(Request $request, string $website, ManageWebsiteBranding $branding): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'tagline' => ['nullable', 'string', 'max:160'],
            'about' => ['nullable', 'string', 'max:'.WebsiteAbout::MAX_LENGTH],
            'theme' => ['required', Rule::enum(WebsiteTheme::class)],

            // Six hex digits, lowercase. The database holds the column to the
            // same shape, so a colour that reaches it is one a browser renders.
            'primary_color' => ['required', 'string', 'regex:/^#[0-9a-f]{6}$/'],
            'secondary_color' => ['required', 'string', 'regex:/^#[0-9a-f]{6}$/'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:32'],
            'contact_address' => ['nullable', 'string', 'max:500'],

            // The banner image is the link: an address on this shop, or https.
            'banner_link_url' => ['nullable', 'string', 'max:'.BannerLink::MAX_LENGTH, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && trim($value) !== '' && ! BannerLink::isAcceptable(trim($value))) {
                    $fail(__('website.refused.banner_link_invalid'));
                }
            }],
        ]);

        $validated['about'] = WebsiteAbout::fromEditor($validated['about'] ?? null);
        $validated['banner_link_url'] = BannerLink::normalise($validated['banner_link_url'] ?? null);

        $this->attempt(fn () => $branding->update($record, $this->person($request), [
            ...$validated,
            'theme' => WebsiteTheme::from($validated['theme']),
        ]));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.settings_saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * What the shop tells its customers about their orders (D42): email
     * (free) and SMS (charged to the owner's wallet), each per moment.
     */
    public function updateNotifications(Request $request, string $website): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $request->validate(WebsiteNotificationSettings::rules());

        if ($record->status->isTerminal()) {
            throw ValidationException::withMessages(['website' => __('website.refused.not_editable')]);
        }

        app(WebsiteNotificationSettings::class)->save($record, $this->person($request), $request->only(WebsiteNotificationSettings::CHANNELS));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('messaging.website.saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * Whether this shop offers online payment at checkout (D41). Off leaves
     * cash on delivery as the only way to pay; payments already started are
     * not touched. The storefront is told to read its site again.
     */
    public function updateOnlinePayment(Request $request, string $website): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        if ($record->status->isTerminal()) {
            throw ValidationException::withMessages(['website' => __('website.refused.not_editable')]);
        }

        $enabled = (bool) $validated['enabled'];
        $config = $record->payment_config;
        $before = app(StorefrontPaymentHub::class)->onlineEnabledFor($record);
        $config['online'] = [...(array) data_get($config, 'online', []), 'enabled' => $enabled];

        $record->forceFill(['payment_config' => $config])->save();

        if ($before !== $enabled) {
            app(RecordAuditLog::class)->handle(new AuditEntry(
                action: 'website.online_payment_changed',
                actorId: $this->person($request)->id,
                auditableType: Website::class,
                auditableId: $record->id,
                before: ['enabled' => $before],
                after: ['enabled' => $enabled],
                accountId: $record->business_account_id,
                module: 'website',
            ));
            app(AnnounceWebsiteUpdated::class)->handle($record);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payment_hub.website.saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * Who covers the payment gateway fee on this storefront's online orders
     * (D54): off — the Partner, from the order's settlement (the default); on
     * — the customer, inside the total they pay. The Partner's own choice.
     */
    public function updateGatewayFee(Request $request, string $website): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'customer_pays' => ['required', 'boolean'],
        ]);

        if ($record->status->isTerminal()) {
            throw ValidationException::withMessages(['website' => __('website.refused.not_editable')]);
        }

        $customerPays = (bool) $validated['customer_pays'];
        $before = PaymentGatewayFee::customerPays($record);
        $config = $record->payment_config;
        $config['gateway_fee'] = ['customer_pays' => $customerPays];

        $record->forceFill(['payment_config' => $config])->save();

        if ($before !== $customerPays) {
            app(RecordAuditLog::class)->handle(new AuditEntry(
                action: 'website.gateway_fee_payer_changed',
                actorId: $this->person($request)->id,
                auditableType: Website::class,
                auditableId: $record->id,
                before: ['customer_pays' => $before],
                after: ['customer_pays' => $customerPays],
                accountId: $record->business_account_id,
                module: 'website',
            ));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payments.gateway_fee.website_saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * Links to the shop's own social media, one per network.
     */
    public function updateSocial(Request $request, string $website, ManageWebsiteBranding $branding): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate(SocialLinks::rules());

        $this->attempt(fn () => $branding->update($record, $this->person($request), [
            'social_links' => SocialLinks::normalise($validated['social_links'] ?? null),
        ]));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.social_saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * Upload a logo, banner or favicon.
     *
     * POST rather than PUT because a browser cannot send a file with PUT.
     */
    public function updateImage(
        Request $request,
        string $website,
        string $asset,
        ManageWebsiteBranding $branding,
    ): RedirectResponse {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $request->validate([
            'image' => [
                'required', 'file',
                'mimetypes:'.implode(',', WebsiteImageStore::ACCEPTED_MIME_TYPES),
                'max:'.(int) (WebsiteImageStore::MAX_BYTES / 1024),
            ],
        ]);

        $file = $request->file('image');

        abort_if(! $file instanceof UploadedFile, 422);

        $this->attempt(fn () => $branding->putImage($record, $this->person($request), $asset, $file));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.image_saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    public function destroyImage(
        Request $request,
        string $website,
        string $asset,
        ManageWebsiteBranding $branding,
    ): RedirectResponse {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $this->attempt(fn () => $branding->removeImage($record, $this->person($request), $asset));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.image_removed')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * Add a picture to the home page slider: the picture, a
     * caption (its alt text) and a link.
     */
    public function storeSlide(Request $request, string $website, ManageWebsiteSlides $slides): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'image' => ['required', ...$this->imageRules()],
            ...$this->slideDetailRules(),
        ]);

        $image = $request->file('image');

        abort_if(! $image instanceof UploadedFile, 422);

        $this->attempt(fn () => $slides->add(
            $record,
            $this->person($request),
            $image,
            ['title' => $validated['title'] ?? null, 'link_url' => $validated['link_url'] ?? null],
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.slide_added')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * Change a slide: caption, link, shown or hidden, its picture. Only the
     * fields sent are changed. POST, because a browser sends files no other way.
     */
    public function updateSlide(Request $request, string $website, string $slide, ManageWebsiteSlides $slides): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $model = $record->slides()->where('public_id', $slide)->first();

        abort_if($model === null, 404);

        $validated = $request->validate([
            'image' => ['nullable', ...$this->imageRules()],
            'is_active' => ['sometimes', 'boolean'],
            ...array_map(fn (array $rules) => ['sometimes', ...$rules], $this->slideDetailRules()),
        ]);

        $image = $request->file('image');
        $details = array_intersect_key($validated, array_flip(['title', 'link_url', 'is_active']));

        if (array_key_exists('is_active', $details)) {
            $details['is_active'] = (bool) $details['is_active'];
        }

        $this->attempt(fn () => $slides->update(
            $model,
            $this->person($request),
            $details,
            $image instanceof UploadedFile ? $image : null,
        ));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.slide_saved')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    public function destroySlide(Request $request, string $website, string $slide, ManageWebsiteSlides $slides): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $model = $record->slides()->where('public_id', $slide)->first();

        abort_if($model === null, 404);

        $this->attempt(fn () => $slides->remove($model, $this->person($request)));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.slide_removed')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * Put the slides in a new order: every slide's id, first to last.
     */
    public function reorderSlides(Request $request, string $website, ManageWebsiteSlides $slides): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'slides' => ['required', 'array', 'max:'.ManageWebsiteSlides::MAX_SLIDES],
            'slides.*' => ['required', 'string', 'max:26'],
        ]);

        /** @var list<string> $order */
        $order = array_values($validated['slides']);

        $this->attempt(fn () => $slides->reorder($record, $this->person($request), $order));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('website.flash.slides_reordered')]);

        return $this->toSection($request, 'websites.settings.edit', $record->public_id);
    }

    /**
     * A picture as the logo and the banner take it: JPEG, PNG or WebP, 2 MB at most.
     *
     * @return list<string>
     */
    protected function imageRules(): array
    {
        return [
            'file',
            'mimetypes:'.implode(',', WebsiteImageStore::ACCEPTED_MIME_TYPES),
            'max:'.(int) (WebsiteImageStore::MAX_BYTES / 1024),
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function slideDetailRules(): array
    {
        return [
            'title' => ['nullable', 'string', 'max:160'],
            // Where a tap on the slide goes: an address on this shop, or https.
            'link_url' => ['nullable', 'string', 'max:'.BannerLink::MAX_LENGTH, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && trim($value) !== '' && ! BannerLink::isAcceptable(trim($value))) {
                    $fail(__('website.refused.banner_link_invalid'));
                }
            }],
        ];
    }

    /**
     * @param  callable(): mixed  $step
     */
    protected function attempt(callable $step): void
    {
        try {
            $step();
        } catch (WebsiteRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }
    }

    protected function websiteFor(Request $request, string $website): Website
    {
        $record = $this->overview->findForAccount($this->businessAccountFor($request), $website);

        abort_if($record === null, 404);

        return $record;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
