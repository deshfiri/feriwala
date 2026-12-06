<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\WebsiteOrderPayload;
use App\Domain\Website\Actions\RecordWebsiteCustomer;
use App\Domain\Website\Api\StorefrontError;
use App\Domain\Website\Customers\CustomerVerificationCodes;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Exceptions\WebsiteCustomerRefused;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCustomer;
use App\Domain\Website\Queries\CustomerAccountOrders;
use App\Support\Localization\Locale;
use App\Support\Localization\MobileNumber;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * A storefront's own customers (contract §6.2, P5-13) and their accounts (D53).
 *
 * Guest checkout is the default path and never creates an ERP account. A
 * customer is keyed on their normalised mobile number **on this website**: the
 * same number or email on another partner's shop is another customer and
 * another account, never merged, and nothing here reaches across.
 *
 * **Submitting a number that is already known grants nothing.** Without a code
 * the answer is the same either way and what is recorded is not overwritten.
 * With a code the customer proves they own the number or email
 * (`verification`), which opens their account fully: their earlier guest
 * orders on this website come into it ({@see CustomerAccountOrders}).
 */
class CustomerController extends StorefrontController
{
    public function __construct(
        protected RecordWebsiteCustomer $customers,
        protected MobileNumber $mobiles,
        protected CustomerVerificationCodes $codes,
        protected CustomerAccountOrders $accountOrders,
        protected WebsiteOrderPayload $payload,
        protected DatabaseManager $database,
    ) {}

    /**
     * Send a code to a number or email the customer says is theirs. The answer
     * is the same whether or not it belongs to a customer.
     */
    public function verificationCode(Request $request): JsonResponse
    {
        $website = $this->website($request);

        $validator = Validator::make($request->all(), [
            'channel' => ['required', 'string', 'in:mobile,email'],
            'to' => ['required', 'string', 'max:254'],
            'locale' => ['nullable', 'string', 'in:en,bn'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($request, $validator->errors()->toArray());
        }

        $channel = $this->channel((string) $request->input('channel'));
        $to = $this->identifier($channel, (string) $request->input('to'));

        if ($to === null) {
            return $channel === 'email'
                ? $this->invalid($request, ['to' => ['That is not an email address.']])
                : StorefrontError::respond($request, 422, 'invalid_mobile_number', 'That mobile number could not be resolved.');
        }

        $wait = $this->codes->secondsUntilResend($website, $channel, $to);

        if ($wait > 0) {
            return StorefrontError::respond($request, 429, 'code_too_soon', 'A code was sent a moment ago; wait before asking again.', ['retry_after' => $wait], ['Retry-After' => (string) $wait]);
        }

        $this->codes->send($website, $channel, $to, Locale::parse($request->string('locale')->toString()));

        return new JsonResponse(['sent' => true, 'resend_after' => 60], 202);
    }

    /**
     * Check a code without opening or changing an account: what the storefront
     * asks before it lets someone set a new password (D53). A right code is used
     * up. A proven number also marks that number verified on this website's
     * customer who holds it, if there is one; nothing else changes.
     */
    public function checkVerificationCode(Request $request): JsonResponse
    {
        $website = $this->website($request);

        $validator = Validator::make($request->all(), [
            'channel' => ['required', 'string', 'in:mobile,email'],
            'to' => ['required', 'string', 'max:254'],
            'code' => ['required', 'string', 'max:8'],
        ]);

        if ($validator->fails()) {
            return $this->invalid($request, $validator->errors()->toArray());
        }

        $channel = $this->channel((string) $request->input('channel'));
        $to = $this->identifier($channel, (string) $request->input('to'));

        if ($to === null) {
            return $channel === 'email'
                ? $this->invalid($request, ['to' => ['That is not an email address.']])
                : StorefrontError::respond($request, 422, 'invalid_mobile_number', 'That mobile number could not be resolved.');
        }

        if (! $this->codes->check($website, $channel, $to, (string) $request->input('code'))) {
            return $this->refused($request, WebsiteCustomerRefused::verificationFailed());
        }

        $customer = $channel === 'mobile'
            ? WebsiteCustomer::query()->where('website_id', $website->id)->where('mobile', $to)->first()
            : null;

        if ($customer !== null && $customer->mobile_verified_at === null) {
            $customer = $this->customers->confirm($customer, 'mobile');
        }

        return new JsonResponse([
            'verified' => true,
            'customer' => $customer === null ? null : $this->answer($customer)->getData(true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $website = $this->website($request);

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:160'],
            'phone' => ['required', 'string', 'max:32'],
            'email' => ['nullable', 'email', 'max:254'],
            'storefront_customer_reference' => ['nullable', 'string', 'max:64'],
            'is_guest' => ['sometimes', 'boolean'],
            ...$this->verificationRules(),
        ]);

        if ($validator->fails()) {
            return $this->invalid($request, $validator->errors()->toArray());
        }

        /** @var array<string, mixed> $input */
        $input = $validator->validated();
        $mobile = $this->mobiles->normalise((string) $input['phone']);

        if ($mobile === null) {
            return StorefrontError::respond($request, 422, 'invalid_mobile_number', 'That mobile number could not be resolved.');
        }

        $details = new WebsiteCustomerDetails(
            name: trim((string) $input['name']),
            mobile: $mobile,
            email: $input['email'] ?? null,
            reference: $input['storefront_customer_reference'] ?? null,
            isGuest: (bool) ($input['is_guest'] ?? true),
        );

        $verification = $input['verification'] ?? null;

        // Without a code: as before, a known number grants nothing.
        if (! is_array($verification)) {
            return $this->answer($this->customers->findOrRecord($website, $details), 201);
        }

        $channel = $this->channel((string) $verification['channel']);
        $to = $this->identifier($channel, $channel === 'email' ? (string) ($input['email'] ?? '') : $mobile);

        if ($to === null || ! $this->codes->check($website, $channel, $to, (string) $verification['code'])) {
            return $this->refused($request, WebsiteCustomerRefused::verificationFailed());
        }

        try {
            $customer = $this->database->transaction(function () use ($website, $details, $channel): WebsiteCustomer {
                if ($channel === 'mobile') {
                    return $this->customers->claim($website, $details);
                }

                // A proven email on an unproven number: it may only mark the
                // email of a record this submission created, never another's.
                $existed = WebsiteCustomer::query()->where('website_id', $website->id)->where('mobile', $details->mobile)->exists();
                $customer = $this->customers->findOrRecord($website, $details);

                return $existed ? $customer : $this->customers->confirm($customer, 'email');
            });
        } catch (WebsiteCustomerRefused $refused) {
            return $this->refused($request, $refused);
        }

        return $this->answer($customer, 201);
    }

    public function update(Request $request, string $customer): JsonResponse
    {
        $website = $this->website($request);
        $record = $this->find($website, $customer);

        if ($record === null) {
            return StorefrontError::respond($request, 404, 'not_found', 'No such customer on this website.');
        }

        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'string', 'max:160'],
            'phone' => ['sometimes', 'string', 'max:32'],
            'email' => ['sometimes', 'nullable', 'email', 'max:254'],
            'storefront_customer_reference' => ['sometimes', 'nullable', 'string', 'max:64'],
            'is_guest' => ['sometimes', 'boolean'],
            ...$this->verificationRules(),
        ]);

        if ($validator->fails()) {
            return $this->invalid($request, $validator->errors()->toArray());
        }

        /** @var array<string, mixed> $input */
        $input = $validator->validated();
        $changes = [];

        if (isset($input['name'])) {
            $changes['name'] = trim((string) $input['name']);
        }

        if (isset($input['phone'])) {
            $mobile = $this->mobiles->normalise((string) $input['phone']);

            if ($mobile === null) {
                return StorefrontError::respond($request, 422, 'invalid_mobile_number', 'That mobile number could not be resolved.');
            }

            $changes['mobile'] = $mobile;
        }

        if (array_key_exists('email', $input)) {
            $changes['email'] = $input['email'];
        }

        if (array_key_exists('storefront_customer_reference', $input)) {
            $changes['reference'] = $input['storefront_customer_reference'];
        }

        if (isset($input['is_guest'])) {
            $changes['is_guest'] = (bool) $input['is_guest'];
        }

        $verification = $input['verification'] ?? null;
        $channel = is_array($verification) ? $this->channel((string) $verification['channel']) : null;

        // The code proves the number or email as it will be after this change.
        if (is_array($verification) && $channel !== null) {
            $target = $channel === 'email'
                ? (array_key_exists('email', $changes) ? (string) $changes['email'] : (string) $record->email)
                : ($changes['mobile'] ?? $record->mobile);
            $to = $this->identifier($channel, $target);

            if ($to === null || ! $this->codes->check($website, $channel, $to, (string) $verification['code'])) {
                return $this->refused($request, WebsiteCustomerRefused::verificationFailed());
            }
        }

        try {
            $this->database->transaction(function () use ($record, $changes, $channel): void {
                $this->customers->update($record, $changes);

                if ($channel !== null) {
                    $this->customers->confirm($record->refresh(), $channel);
                }
            });
        } catch (WebsiteCustomerRefused $refused) {
            return $this->refused($request, $refused);
        }

        return $this->answer($record->refresh());
    }

    /**
     * The orders in the customer's account on this website, newest first, a
     * numbered page at a time.
     */
    public function orders(Request $request, string $customer): JsonResponse
    {
        $website = $this->website($request);
        $record = $this->find($website, $customer);

        if ($record === null) {
            return StorefrontError::respond($request, 404, 'not_found', 'No such customer on this website.');
        }

        $perPage = max(1, min(50, $request->integer('limit', 20)));
        $page = max(1, min(10000, $request->integer('page', 1)));
        $orders = $this->accountOrders->forAccount($record)->paginate($perPage, ['*'], 'page', $page);

        return new JsonResponse($this->withLegacyMoney([
            'data' => collect($orders->items())->map(fn (Order $order) => $this->payload->for($order))->all(),
            'meta' => [
                'page' => $orders->currentPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
                'last_page' => $orders->lastPage(),
                'has_more' => $orders->hasMorePages(),
                'verified' => [
                    'mobile' => $record->mobile_verified_at !== null,
                    'email' => $record->email_verified_at !== null,
                ],
            ],
        ]));
    }

    protected function find(Website $website, string $publicId): ?WebsiteCustomer
    {
        /** @var WebsiteCustomer|null $customer */
        $customer = WebsiteCustomer::query()
            ->where('website_id', $website->id)
            ->where('public_id', $publicId)
            ->first();

        return $customer;
    }

    /**
     * @return 'mobile'|'email'
     */
    protected function channel(string $value): string
    {
        return $value === 'email' ? 'email' : 'mobile';
    }

    /**
     * The normalised number (E.164) or email a code is bound to, or null.
     */
    protected function identifier(string $channel, string $value): ?string
    {
        if ($channel === 'email') {
            $email = WebsiteCustomer::normaliseEmail($value);

            return $email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null;
        }

        return $this->mobiles->normalise($value);
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function verificationRules(): array
    {
        return [
            'verification' => ['sometimes', 'array'],
            'verification.channel' => ['required_with:verification', 'string', 'in:mobile,email'],
            'verification.code' => ['required_with:verification', 'string', 'max:8'],
        ];
    }

    protected function answer(WebsiteCustomer $customer, int $status = 200): JsonResponse
    {
        return new JsonResponse([
            'id' => $customer->public_id,
            'registered_at' => $customer->registered_at?->toIso8601String(),
            'mobile_verified' => $customer->mobile_verified_at !== null,
            'email_verified' => $customer->email_verified_at !== null,
        ], $status);
    }

    protected function refused(Request $request, WebsiteCustomerRefused $refused): JsonResponse
    {
        return StorefrontError::respond($request, $refused->status, $refused->errorCode, $refused->getMessage());
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     */
    protected function invalid(Request $request, array $errors): JsonResponse
    {
        return StorefrontError::respond($request, 422, 'validation_failed', 'The customer could not be read.', ['fields' => $errors]);
    }
}
