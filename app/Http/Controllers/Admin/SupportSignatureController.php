<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\SupportTicket\SupportSignatures;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Support → My signature: how the emails an agent's replies send to partners
 * are signed. Anyone on the support side who may reply to tickets
 * (`support.create`) keeps their own; nobody else's.
 */
class SupportSignatureController extends Controller
{
    public function __construct(
        protected SupportSignatures $signatures,
        protected SupportTicketAccess $access,
    ) {}

    public function edit(Request $request): Response
    {
        $user = $this->agent($request);

        return Inertia::render('admin/support/signature', [
            'agent' => ['name' => $user->name, 'email' => (string) $user->email],
            'profile' => $this->signatures->profileOf($user),
            'parts' => $this->signatures->parts(),
            'preview' => $this->signatures->for($user),
        ]);
    }

    public function update(Request $request, RecordAuditLog $audit): RedirectResponse
    {
        $user = $this->agent($request);

        $change = $this->signatures->save($user, $request->validate(SupportSettingsController::signatureRules()), $user);

        $audit->handle(new AuditEntry(
            action: 'support.agent_signature_updated',
            actorId: $user->id,
            before: $change['before'],
            after: [...$change['after'], 'agent' => $user->public_id],
            module: 'support',
        ));

        return back()->with('success', __('support.flash.signature_saved'));
    }

    protected function agent(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $this->access->isStaff($user) && $user->can('support.create'), 403);

        return $user;
    }
}
