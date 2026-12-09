<?php

namespace App\Domain\Notification\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\AnnouncementAudience;
use App\Domain\Notification\Jobs\DeliverPartnerAnnouncement;
use App\Domain\Notification\Models\PartnerAnnouncement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Sends an update to Banij's partners: records it, works out who it reaches,
 * and queues the deliveries in batches so a send to every partner never ties
 * up a request. Audited with who sent what, to whom and how.
 */
class SendPartnerAnnouncement
{
    /** Partners per queued batch. */
    public const BATCH = 100;

    public function __construct(
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  array{channels: list<string>, audience: AnnouncementAudience, account_ids: list<int>, email_subject: string|null, email_body: string|null, sms_body: string|null}  $input
     */
    public function handle(User $actor, array $input): PartnerAnnouncement
    {
        $accountIds = $this->recipients($input['audience'], $input['account_ids']);

        $announcement = DB::transaction(function () use ($actor, $input, $accountIds) {
            $announcement = PartnerAnnouncement::create([
                'channels' => array_values(array_intersect(PartnerAnnouncement::CHANNELS, $input['channels'])),
                'audience' => $input['audience'],
                'account_ids' => $input['audience'] === AnnouncementAudience::Selected ? $accountIds : null,
                'email_subject' => $input['email_subject'],
                'email_body' => $input['email_body'],
                'sms_body' => $input['sms_body'],
                'status' => 'sent',
                'recipients' => count($accountIds),
                'created_by' => $actor->id,
                'sent_at' => now(),
            ]);

            $this->audit->handle(new AuditEntry(
                action: 'notification.partner_update_sent',
                actorId: $actor->id,
                auditableType: PartnerAnnouncement::class,
                auditableId: $announcement->id,
                after: [
                    'channels' => $announcement->channels,
                    'audience' => $announcement->audience->value,
                    'recipients' => $announcement->recipients,
                    'subject' => $announcement->email_subject,
                ],
                module: 'notification',
            ));

            return $announcement;
        });

        // Queued once the update is saved, so no batch can run before its row exists.
        DB::afterCommit(function () use ($announcement, $accountIds): void {
            foreach (array_chunk($accountIds, self::BATCH) as $batch) {
                DeliverPartnerAnnouncement::dispatch($announcement->id, $batch);
            }
        });

        return $announcement;
    }

    /**
     * The business accounts an audience covers, each with an owner to write to.
     *
     * @param  list<int>  $selected
     * @return list<int>
     */
    public function recipients(AnnouncementAudience $audience, array $selected = []): array
    {
        $query = BusinessAccount::query()->whereNotNull('owner_id');
        $statuses = $audience->statuses();

        if ($statuses === null) {
            $query->whereIn('id', $selected === [] ? [0] : $selected);
        } else {
            $query->whereIn('status', $statuses);
        }

        return array_values($query->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all());
    }
}
