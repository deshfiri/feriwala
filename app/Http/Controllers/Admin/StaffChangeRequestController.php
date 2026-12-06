<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Actions\ManageStaffChangeRequest;
use App\Domain\Access\Models\StaffChangeRequest;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Answering a change one Super Admin asked to make to another's login.
 *
 * Only the person the request is about approves or rejects it, and only the
 * Super Admin who asked withdraws it -- checked here for a clean 403 and again
 * in {@see ManageStaffChangeRequest}, which is the guard. Approving sits behind
 * a freshly confirmed password (the route's `RequirePassword`), because it is
 * the moment the change is actually made.
 */
class StaffChangeRequestController extends Controller
{
    public function __construct(
        protected ManageStaffChangeRequest $requests,
    ) {}

    public function approve(Request $request, StaffChangeRequest $staffChangeRequest): RedirectResponse
    {
        $actor = $this->actor($request);
        abort_unless($staffChangeRequest->subject_id === $actor->id, 403);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->guard(fn () => $this->requests->approve($staffChangeRequest, $actor, $validated['note'] ?? null));

        return back()->with('success', __('access.requests.approved'));
    }

    public function reject(Request $request, StaffChangeRequest $staffChangeRequest): RedirectResponse
    {
        $actor = $this->actor($request);
        abort_unless($staffChangeRequest->subject_id === $actor->id, 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $this->guard(fn () => $this->requests->reject($staffChangeRequest, $actor, $validated['reason']));

        return back()->with('success', __('access.requests.rejected'));
    }

    public function withdraw(Request $request, StaffChangeRequest $staffChangeRequest): RedirectResponse
    {
        $actor = $this->actor($request);
        abort_unless($staffChangeRequest->requester_id === $actor->id, 403);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $this->guard(fn () => $this->requests->withdraw($staffChangeRequest, $actor, $validated['reason']));

        return back()->with('success', __('access.requests.withdrawn'));
    }

    protected function guard(callable $decide): void
    {
        try {
            $decide();
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['request' => $exception->getMessage()]);
        }
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_if(! $actor instanceof User, 403);

        return $actor;
    }
}
