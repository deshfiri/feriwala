<?php

namespace App\Http\Controllers\Admin;

use App\Domain\SupportTicket\Models\SupportSavedReply;
use App\Domain\SupportTicket\SupportTicketAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Saved replies: messages an agent sends again from the reply box with "/".
 *
 * The team's are shared with every agent and kept by whoever runs support
 * settings (`support.manage_settings`); an agent who answers tickets
 * (`support.create`) keeps their own. Nobody sees or changes another agent's.
 */
class SupportSavedReplyController extends Controller
{
    public function __construct(protected SupportTicketAccess $access) {}

    public function index(Request $request): Response
    {
        $agent = $this->agent($request);

        $replies = SupportSavedReply::query()->availableTo($agent)->orderBy('title')->get();

        return Inertia::render('admin/support/saved-replies', [
            'team' => $replies->filter->isTeams()->map(fn (SupportSavedReply $reply) => self::row($reply))->values()->all(),
            'mine' => $replies->reject->isTeams()->map(fn (SupportSavedReply $reply) => self::row($reply))->values()->all(),
            'can' => [
                'manage_team' => $agent->can('support.manage_settings'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $agent = $this->agent($request);

        $scope = $request->string('scope')->toString() === 'team' ? 'team' : 'mine';
        abort_if($scope === 'team' && ! $agent->can('support.manage_settings'), 403);

        $owner = $scope === 'team' ? null : $agent->id;
        $validated = $request->validate($this->rules($owner));

        SupportSavedReply::query()->create([
            'user_id' => $owner,
            'title' => trim($validated['title']),
            'shortcut' => $validated['shortcut'],
            'body' => trim($validated['body']),
        ]);

        return back()->with('success', __('support.saved_replies.saved'));
    }

    public function update(Request $request, string $reply): RedirectResponse
    {
        $agent = $this->agent($request);
        $record = $this->editable($agent, $reply);

        $validated = $request->validate($this->rules($record->user_id, $record->id));

        $record->forceFill([
            'title' => trim($validated['title']),
            'shortcut' => $validated['shortcut'],
            'body' => trim($validated['body']),
        ])->save();

        return back()->with('success', __('support.saved_replies.saved'));
    }

    public function destroy(Request $request, string $reply): RedirectResponse
    {
        $this->editable($this->agent($request), $reply)->delete();

        return back()->with('success', __('support.saved_replies.deleted'));
    }

    /**
     * One reply as the reply box and this page take it.
     *
     * @return array{id: string, title: string, shortcut: string, body: string, team: bool}
     */
    public static function row(SupportSavedReply $reply): array
    {
        return [
            'id' => $reply->public_id,
            'title' => $reply->title,
            'shortcut' => $reply->shortcut,
            'body' => $reply->body,
            'team' => $reply->isTeams(),
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function rules(?int $owner, ?int $ignore = null): array
    {
        $unique = Rule::unique('support_saved_replies', 'shortcut')
            ->where(fn ($query) => $owner === null ? $query->whereNull('user_id') : $query->where('user_id', $owner));

        return [
            'title' => ['required', 'string', 'max:120'],
            // What follows "/" in the reply box: lower-case letters, digits and dashes.
            'shortcut' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9][a-z0-9-]*$/', $ignore === null ? $unique : $unique->ignore($ignore)],
            'body' => ['required', 'string', 'max:5000'],
        ];
    }

    /** A reply this agent may change: the team's for a settings manager, their own otherwise. */
    protected function editable(User $agent, string $publicId): SupportSavedReply
    {
        $record = SupportSavedReply::query()->availableTo($agent)->where('public_id', $publicId)->firstOrFail();

        abort_if($record->isTeams() && ! $agent->can('support.manage_settings'), 403);

        return $record;
    }

    protected function agent(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $this->access->isStaff($user) && $user->can('support.create'), 403);

        return $user;
    }
}
