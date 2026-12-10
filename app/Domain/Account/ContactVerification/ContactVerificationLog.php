<?php

namespace App\Domain\Account\ContactVerification;

use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes and reads the history of contact verification, for Banij users
 * (partners and staff) and Suppliers alike: who sent a code, how a channel
 * was verified (code, link, or staff after another check), resets and
 * changes of contact.
 *
 * The history is evidence, never the switch: whether a channel is verified
 * is still the `*_verified_at` column on the identity.
 */
class ContactVerificationLog
{
    /** Set just before an email is marked verified by code, so the `Verified` listener records the right method. */
    private ?ContactMethod $expectedEmailMethod = null;

    /**
     * @param  User|Supplier  $identity
     * @param  array{method?: ContactMethod|null, check_method?: ManualCheckMethod|null, actor_id?: int|null, reason?: string|null, remarks?: string|null, evidence_disk?: string|null, evidence_path?: string|null, evidence_name?: string|null, contact?: string|null}  $details
     */
    public function record(Model $identity, string $channel, string $event, array $details = []): void
    {
        $contact = $details['contact'] ?? ($channel === 'email' ? $identity->email : $identity->mobile);

        ContactVerificationEvent::query()->create([
            'identity_type' => self::typeOf($identity),
            'identity_id' => $identity->getKey(),
            'channel' => $channel,
            'event' => $event,
            'method' => ($details['method'] ?? null)?->value,
            'check_method' => ($details['check_method'] ?? null)?->value,
            'contact_hint' => $contact === null ? null : self::hint($channel, (string) $contact),
            'actor_id' => $details['actor_id'] ?? null,
            'reason' => $details['reason'] ?? null,
            'remarks' => $details['remarks'] ?? null,
            'evidence_disk' => $details['evidence_disk'] ?? null,
            'evidence_path' => $details['evidence_path'] ?? null,
            'evidence_name' => $details['evidence_name'] ?? null,
            'created_at' => now(),
        ]);
    }

    /**
     * Records a verification the person completed themselves. Never lets a
     * history write undo the verification it describes.
     *
     * @param  User|Supplier  $identity
     */
    public function verified(Model $identity, string $channel, ContactMethod $method): void
    {
        try {
            $this->record($identity, $channel, ContactVerificationEvent::VERIFIED, ['method' => $method]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function expectEmailMethod(?ContactMethod $method): void
    {
        $this->expectedEmailMethod = $method;
    }

    public function takeExpectedEmailMethod(): ContactMethod
    {
        $method = $this->expectedEmailMethod ?? ContactMethod::EmailLink;
        $this->expectedEmailMethod = null;

        return $method;
    }

    /**
     * Newest first, for the staff workspace.
     *
     * @param  User|Supplier  $identity
     * @return array<int, array<string, mixed>>
     */
    public function history(Model $identity, int $limit = 50): array
    {
        return ContactVerificationEvent::query()
            ->with('actor:id,name')
            ->where('identity_type', self::typeOf($identity))
            ->where('identity_id', $identity->getKey())
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (ContactVerificationEvent $event) => [
                'id' => $event->id,
                'channel' => $event->channel,
                'event' => $event->event,
                'event_label' => __('contact_verification.events.'.$event->event),
                'method' => $event->method,
                'method_label' => $event->method === null ? null : ContactMethod::from($event->method)->label(),
                'check_method_label' => $event->check_method === null ? null : ManualCheckMethod::from($event->check_method)->label(),
                'contact' => $event->contact_hint,
                'actor' => $event->actor?->name,
                'reason' => $event->reason,
                'remarks' => $event->remarks,
                'has_evidence' => $event->evidence_path !== null,
                'evidence_name' => $event->evidence_name,
                'at' => $event->created_at->toIso8601String(),
            ])
            ->all();
    }

    /**
     * The newest verification event for a channel, if the channel is verified.
     *
     * @param  User|Supplier  $identity
     */
    public function latestVerification(Model $identity, string $channel): ?ContactVerificationEvent
    {
        return ContactVerificationEvent::query()
            ->with('actor:id,name')
            ->where('identity_type', self::typeOf($identity))
            ->where('identity_id', $identity->getKey())
            ->where('channel', $channel)
            ->whereIn('event', [ContactVerificationEvent::VERIFIED, ContactVerificationEvent::MANUALLY_VERIFIED, ContactVerificationEvent::RESET, ContactVerificationEvent::CONTACT_CHANGED])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @param  User|Supplier  $identity
     */
    public static function typeOf(Model $identity): string
    {
        return $identity instanceof Supplier ? 'supplier' : 'user';
    }

    /**
     * Enough of the contact to tell two apart in the history, not enough to
     * reuse: `+88017•••••678`, `ra•••@example.com`.
     */
    public static function hint(string $channel, string $contact): string
    {
        if ($channel === 'email') {
            [$local, $domain] = array_pad(explode('@', $contact, 2), 2, '');

            return Str::limit(Str::substr($local, 0, 2).'•••@'.$domain, 60, '');
        }

        $length = Str::length($contact);

        if ($length <= 9) {
            return Str::substr($contact, 0, 3).str_repeat('•', max(0, $length - 5)).Str::substr($contact, -2);
        }

        return Str::substr($contact, 0, 6).str_repeat('•', $length - 9).Str::substr($contact, -3);
    }
}
