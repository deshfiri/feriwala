<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\ContactVerification\ContactVerifications;
use App\Domain\Account\Exceptions\CodeNotSent;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Exceptions\SmsEventSwitchedOff;
use App\Domain\Storage\ManagedStorage;
use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Contact verification from the staff account pages, for partners (the
 * account owner) and Suppliers: sending a code, resetting a verification,
 * and opening the evidence a manual verification was recorded with.
 *
 * Staff never see or handle a code; the person types it themselves.
 */
class ContactVerificationController extends Controller
{
    public function __construct(
        protected ContactVerifications $verifications,
        protected RecordAuditLog $audit,
        protected ManagedStorage $storage,
    ) {}

    public function sendForSupplier(Request $request, Supplier $supplier, string $channel): RedirectResponse
    {
        Gate::authorize('sendVerificationCode', $supplier);

        return $this->send($request, $supplier, $channel);
    }

    public function sendForAccount(Request $request, BusinessAccount $account, string $channel): RedirectResponse
    {
        Gate::authorize('sendVerificationCode', $account);

        return $this->send($request, $account->owner()->firstOrFail(), $channel);
    }

    public function resetForSupplier(Request $request, Supplier $supplier, string $channel): RedirectResponse
    {
        Gate::authorize('verifyChannel', [$supplier, $channel]);

        return $this->reset($request, $supplier, $channel);
    }

    public function resetForAccount(Request $request, BusinessAccount $account, string $channel): RedirectResponse
    {
        Gate::authorize('verifyContactChannel', [$account, $channel]);

        return $this->reset($request, $account->owner()->firstOrFail(), $channel);
    }

    public function evidenceForSupplier(Request $request, Supplier $supplier, ContactVerificationEvent $event): Response
    {
        abort_unless($event->identity_type === 'supplier' && $event->identity_id === $supplier->id, 404);
        Gate::authorize('verifyChannel', [$supplier, $event->channel]);

        return $this->evidence($request, $supplier, $event);
    }

    public function evidenceForAccount(Request $request, BusinessAccount $account, ContactVerificationEvent $event): Response
    {
        $owner = $account->owner()->firstOrFail();

        abort_unless($event->identity_type === 'user' && $event->identity_id === $owner->id, 404);
        Gate::authorize('verifyContactChannel', [$account, $event->channel]);

        return $this->evidence($request, $owner, $event);
    }

    /**
     * @param  User|Supplier  $identity
     */
    protected function send(Request $request, Model $identity, string $channel): RedirectResponse
    {
        try {
            $this->verifications->send($identity, $channel, $this->actor($request));
        } catch (ResendTooSoon $wait) {
            throw ValidationException::withMessages(['contact' => __('contact_verification.errors.too_soon', ['seconds' => $wait->secondsRemaining])]);
        } catch (SmsEventSwitchedOff) {
            throw ValidationException::withMessages(['contact' => __('contact_verification.errors.sms_off')]);
        } catch (CodeNotSent) {
            throw ValidationException::withMessages(['contact' => __('auth.verify.text_not_sent')]);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['contact' => $refused->getMessage()]);
        }

        return back()->with('success', __('contact_verification.admin.code_sent'));
    }

    /**
     * @param  User|Supplier  $identity
     */
    protected function reset(Request $request, Model $identity, string $channel): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);

        try {
            $this->verifications->reset($identity, $channel, $this->actor($request), $validated['reason']);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }

        return back()->with('success', __('contact_verification.admin.reset_done'));
    }

    /**
     * @param  User|Supplier  $identity
     */
    protected function evidence(Request $request, Model $identity, ContactVerificationEvent $event): Response
    {
        abort_if($event->evidence_path === null || $event->evidence_disk === null, 404);

        $stored = $this->storage->resolveNamedDisk($event->evidence_disk)->get($event->evidence_path);

        abort_if($stored === null, 404);

        $contents = decrypt($stored);

        $this->audit->handle(new AuditEntry(
            action: 'identity.verification_evidence_viewed',
            actorId: $this->actor($request)->id,
            auditableType: $identity::class,
            auditableId: $identity->getKey(),
            after: ['event' => $event->id, 'channel' => $event->channel],
            module: $identity instanceof Supplier ? 'supplier' : 'account',
            isSensitive: true,
        ));

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream';

        return response($contents, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="'.addcslashes((string) $event->evidence_name, '"\\').'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
