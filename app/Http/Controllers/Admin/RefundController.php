<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\Exceptions\SensitiveActionRefused;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Actions\DecideRefund;
use App\Domain\Billing\Actions\ProcessRefund;
use App\Domain\Billing\Enums\RefundStatus;
use App\Domain\Billing\Exceptions\RefundRefused;
use App\Domain\Billing\Models\RefundRequest;
use App\Domain\Order\Actions\RequestCancelledOrderRefund;
use App\Domain\Order\Queries\RefundBook;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Admin → Partner Finance → Refunds (D75): every refund asked for, decided here and
 * then given back.
 *
 * Two steps, by two permissions. Approving or rejecting moves no money. Sending it
 * through the gateway ({@see PaymentRefundController}), or recording that it was
 * given back by hand, does: a fresh password and two-factor, like any reversal.
 */
class RefundController extends Controller
{
    public const MINIMUM_REASON = 10;

    public function __construct(
        protected RefundBook $book,
        protected DecideRefund $decisions,
        protected ProcessRefund $refunds,
    ) {}

    public function index(Request $request): Response
    {
        $actor = $this->require($request, PermissionAction::View);
        $filters = $this->book->filters($request->query());

        return Inertia::render('admin/refunds/index', [
            'refunds' => $this->book->paginate($filters, $actor),
            'totals' => $this->book->totals(),
            'filters' => $filters,
            'statuses' => $this->book->statuses(),
        ]);
    }

    public function show(Request $request, string $refund): Response
    {
        $actor = $this->require($request, PermissionAction::View);
        $record = $this->find($refund);
        $detail = $this->book->detail($record, $actor);

        $mayGiveBack = ! self::movedOn($record)
            && $actor->can(PermissionCatalogue::name(PermissionModule::Payment, PermissionAction::ReverseTransaction));

        $passwordConfirmed = time() - (int) $request->session()->get('auth.password_confirmed_at', 0) < (int) config('auth.password_timeout', 10800);

        // Confirming the password brings the person back here, not to the endpoint,
        // which only takes a submission.
        if ($mayGiveBack && ! $passwordConfirmed) {
            redirect()->setIntendedUrl($request->fullUrl());
        }

        return Inertia::render('admin/refunds/show', [
            'refund' => $detail,
            'can' => [
                'approve' => $record->isOpen() && $actor->can(PermissionCatalogue::name(PermissionModule::Payment, PermissionAction::Approve)),
                'reject' => $record->canBeRejected() && $actor->can(PermissionCatalogue::name(PermissionModule::Payment, PermissionAction::Reject)),
                'reopen' => $record->status === RefundStatus::Rejected
                    && $actor->can(PermissionCatalogue::name(PermissionModule::Payment, PermissionAction::Approve))
                    && $this->book->cancelledOrderOf($record) !== null,
                'send' => $mayGiveBack && $detail['sends_itself'],
                'record' => $mayGiveBack && (! $detail['sends_itself'] || $record->status === RefundStatus::Failed),
            ],
            'security' => [
                'password_confirmed' => $passwordConfirmed,
                'two_factor' => $actor->hasEnabledTwoFactorAuthentication(),
            ],
        ]);
    }

    public function decide(Request $request, string $refund): RedirectResponse
    {
        $validated = $request->validate([
            // Withdrawn: an approval taken back before any money has moved.
            'decision' => ['required', 'in:approve,reject,withdraw'],
            'note' => ['nullable', 'required_unless:decision,approve', 'string', 'max:1000', $request->input('decision') === 'approve' ? 'min:0' : 'min:'.self::MINIMUM_REASON],
        ]);

        $approve = $validated['decision'] === 'approve';
        $actor = $this->require($request, $approve ? PermissionAction::Approve : PermissionAction::Reject);
        $record = $this->find($refund);

        try {
            $approve
                ? $this->decisions->approve($record, $actor, $validated['note'] ?? null)
                : $this->decisions->reject($record, $actor, (string) $validated['note'], withdrawing: $validated['decision'] === 'withdraw');
        } catch (InvalidArgumentException $refused) {
            // Decided by somebody else meanwhile: the form is gone with it, so it is said on top.
            return $record->refresh()->isOpen() === ($validated['decision'] !== 'withdraw')
                ? back()->withErrors(['note' => $refused->getMessage()])
                : back()->with('error', $refused->getMessage());
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __($approve ? 'refunds.flash.approved' : 'refunds.flash.rejected')]);

        return back();
    }

    /**
     * A cancelled order's refund was refused, and is owed after all: a new request is
     * opened for what is left, to be decided like any other.
     */
    public function reopen(Request $request, string $refund, RequestCancelledOrderRefund $cancelled): RedirectResponse
    {
        $actor = $this->require($request, PermissionAction::Approve);
        $order = $this->book->cancelledOrderOf($this->find($refund));
        $opened = $order === null ? null : $cancelled->handle($order, $actor, (string) ($order->cancellation_reason ?? ''));

        if ($opened === null) {
            return back()->with('error', __('refunds.refused.nothing_to_reopen'));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('refunds.flash.reopened')]);

        return redirect()->route('admin.refunds.show', $opened->public_id);
    }

    /** Given back outside Banij, and recorded by whoever did it. */
    public function record(Request $request, string $refund): RedirectResponse
    {
        $actor = $this->require($request, PermissionAction::ReverseTransaction);
        $record = $this->find($refund);

        $validated = $request->validate([
            'how' => ['required', 'string', 'min:'.self::MINIMUM_REASON, 'max:1000'],
            'reference' => ['nullable', 'string', 'max:190'],
        ]);

        try {
            $this->refunds->recordByHand(
                request: $record,
                actor: $actor,
                how: $validated['how'],
                reference: $validated['reference'] ?? null,
                // Behind RequirePassword on the route: reaching here is the confirmation.
                passwordConfirmed: true,
                twoFactorEnabled: $actor->hasEnabledTwoFactorAuthentication(),
            );
        } catch (RefundRefused|SensitiveActionRefused $refused) {
            return self::movedOn($record->refresh())
                ? back()->with('error', $refused->getMessage())
                : back()->withErrors(['how' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('refunds.flash.recorded')]);

        return back();
    }

    /** Whether the refund is no longer one to send or record: done, refused, or with the gateway. */
    public static function movedOn(RefundRequest $refund): bool
    {
        return ! in_array($refund->status, [RefundStatus::Approved, RefundStatus::Failed], true) || $refund->isInFlight();
    }

    protected function require(Request $request, PermissionAction $action): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && $actor->can(PermissionCatalogue::name(PermissionModule::Payment, $action)), 403);

        return $actor;
    }

    protected function find(string $publicId): RefundRequest
    {
        return RefundRequest::query()->where('public_id', $publicId)->firstOrFail();
    }
}
