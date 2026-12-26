<?php

namespace App\Domain\SupportTicket\Actions;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\SupportTicket\Enums\SupportTicketPriority;
use App\Domain\SupportTicket\Enums\SupportTicketStatus;
use App\Domain\SupportTicket\Exceptions\SupportTicketRefused;
use App\Domain\SupportTicket\Models\SupportCategory;
use App\Domain\SupportTicket\Models\SupportTicket;
use App\Domain\SupportTicket\Models\SupportTicketEvent;
use App\Domain\SupportTicket\Models\SupportTicketMessage;
use App\Domain\SupportTicket\Queries\SupportRelatedRecords;
use App\Domain\SupportTicket\SupportAutoAssign;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Domain\Website\Models\Website;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;

/**
 * A partner opening a ticket. The account and the author come from the
 * session, never the form; any record the ticket points at is resolved inside
 * that account. The category routes it to its department, and automatic
 * assignment hands it to the least busy agent there (SupportAutoAssign). With
 * nobody available it still opens, in the unassigned queue.
 */
class OpenSupportTicket
{
    public function __construct(
        protected DatabaseManager $database,
        protected SupportTicketAccess $access,
        protected SupportRelatedRecords $related,
        protected StoreSupportAttachments $attachments,
        protected AnnounceSupportTicketEvent $announce,
        protected SupportAutoAssign $autoAssign,
    ) {}

    /**
     * @param  array{category: string, subject: string, description: string, website?: string|null, related_kind?: string|null, related_id?: string|null}  $input
     * @param  list<UploadedFile>  $files
     */
    public function handle(User $author, BusinessAccount $account, array $input, array $files = []): SupportTicket
    {
        if (! $this->access->partnerMay($author, $account)) {
            throw SupportTicketRefused::because('not_allowed');
        }

        $category = SupportCategory::query()->active()->where('public_id', $input['category'])->first();

        if ($category === null) {
            throw SupportTicketRefused::because('category', 'category');
        }

        $website = null;

        if (filled($input['website'] ?? null)) {
            $website = Website::query()->where('business_account_id', $account->id)->where('public_id', $input['website'])->first();

            if ($website === null) {
                throw SupportTicketRefused::because('related', 'website');
            }
        }

        $related = null;
        $kind = $input['related_kind'] ?? null;

        if (filled($kind) || filled($input['related_id'] ?? null)) {
            if (! in_array($kind, $category->relatedKinds(), true)) {
                throw SupportTicketRefused::because('related_kind', 'related_kind');
            }

            $related = $this->related->resolve($account, (string) $kind, (string) ($input['related_id'] ?? ''));

            if ($related === null) {
                throw SupportTicketRefused::because('related', 'related_id');
            }
        }

        $this->attachments->check($files);

        $now = CarbonImmutable::now();

        $ticket = $this->database->transaction(function () use ($author, $account, $category, $website, $related, $kind, $input, $files, $now) {
            /** @var SupportTicket $ticket */
            $ticket = SupportTicket::query()->create([
                'business_account_id' => $account->id,
                'website_id' => $website?->id,
                'created_by' => $author->id,
                'support_category_id' => $category->id,
                'support_department_id' => $category->department?->is_active ? $category->support_department_id : null,
                'subject' => trim($input['subject']),
                'status' => SupportTicketStatus::Open,
                'priority' => SupportTicketPriority::Normal,
                'related_kind' => $related === null ? null : $kind,
                'related_id' => $related['id'] ?? null,
                'related_label' => $related['label'] ?? null,
                'last_activity_at' => $now,
                'last_partner_message_at' => $now,
            ]);

            /** @var SupportTicketMessage $message */
            $message = $ticket->messages()->create([
                'author_id' => $author->id,
                'author_type' => SupportTicketMessage::BY_PARTNER,
                'visibility' => SupportTicketMessage::PUBLIC,
                'body' => trim($input['description']),
            ]);

            $this->attachments->store($message, $author, $files);

            $ticket->reads()->create(['user_id' => $author->id, 'last_read_at' => $now]);

            $agent = $this->autoAssign->pick($ticket->department);

            if ($agent !== null) {
                $ticket->forceFill(['assigned_to' => $agent->id])->save();
                $ticket->events()->create([
                    'actor_id' => null,
                    'type' => SupportTicketEvent::ASSIGNED,
                    'from_value' => null,
                    'to_value' => $agent->name,
                    'reason' => __('support.assignment.automatic_reason'),
                    'is_public' => false,
                    'created_at' => $now,
                ]);
            }

            return $ticket;
        });

        $this->announce->opened($ticket);

        return $ticket;
    }

    /**
     * A vendor opening a ticket (D137): the vendor comes from the session,
     * never the form. The one record it may point at is a catalogue product;
     * partner records (orders, websites, payments) are never a vendor's.
     *
     * @param  array{category: string, subject: string, description: string, related_kind?: string|null, related_id?: string|null}  $input
     * @param  list<UploadedFile>  $files
     */
    public function forVendor(Supplier $supplier, array $input, array $files = []): SupportTicket
    {
        $category = SupportCategory::query()->active()->where('public_id', $input['category'])->first();

        if ($category === null) {
            throw SupportTicketRefused::because('category', 'category');
        }

        $related = null;
        $kind = $input['related_kind'] ?? null;

        if (filled($kind) || filled($input['related_id'] ?? null)) {
            if ($kind !== 'product') {
                throw SupportTicketRefused::because('related_kind', 'related_kind');
            }

            $related = $this->related->product((string) ($input['related_id'] ?? ''));

            if ($related === null) {
                throw SupportTicketRefused::because('related', 'related_id');
            }
        }

        $this->attachments->check($files);

        $now = CarbonImmutable::now();

        $ticket = $this->database->transaction(function () use ($supplier, $category, $related, $kind, $input, $files, $now) {
            /** @var SupportTicket $ticket */
            $ticket = SupportTicket::query()->create([
                'supplier_id' => $supplier->id,
                'support_category_id' => $category->id,
                'support_department_id' => $category->department?->is_active ? $category->support_department_id : null,
                'subject' => trim($input['subject']),
                'status' => SupportTicketStatus::Open,
                'priority' => SupportTicketPriority::Normal,
                'related_kind' => $related === null ? null : $kind,
                'related_id' => $related['id'] ?? null,
                'related_label' => $related['label'] ?? null,
                'last_activity_at' => $now,
                'last_partner_message_at' => $now,
            ]);

            /** @var SupportTicketMessage $message */
            $message = $ticket->messages()->create([
                'author_id' => null,
                'author_type' => SupportTicketMessage::BY_VENDOR,
                'visibility' => SupportTicketMessage::PUBLIC,
                'body' => trim($input['description']),
            ]);

            $this->attachments->store($message, $supplier, $files);

            $ticket->reads()->create(['supplier_id' => $supplier->id, 'last_read_at' => $now]);

            $agent = $this->autoAssign->pick($ticket->department);

            if ($agent !== null) {
                $ticket->forceFill(['assigned_to' => $agent->id])->save();
                $ticket->events()->create([
                    'actor_id' => null,
                    'type' => SupportTicketEvent::ASSIGNED,
                    'from_value' => null,
                    'to_value' => $agent->name,
                    'reason' => __('support.assignment.automatic_reason'),
                    'is_public' => false,
                    'created_at' => $now,
                ]);
            }

            return $ticket;
        });

        $this->announce->opened($ticket);

        return $ticket;
    }
}
