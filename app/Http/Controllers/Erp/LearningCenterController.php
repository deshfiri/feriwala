<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Learning\LearningViewer;
use App\Http\Controllers\Concerns\ServesLearningCenter;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The Learning Center in the Partner panel (decided 2026-12-14): the published
 * videos meant for partners, or for everyone (D112), to every member of every
 * business account alike. Progress is each person's own.
 */
class LearningCenterController extends Controller
{
    use ResolvesBusinessAccount;
    use ServesLearningCenter;

    protected function viewer(Request $request): LearningViewer
    {
        $account = $this->businessAccountFor($request);

        /** @var User $user */
        $user = $request->user();

        return LearningViewer::partner($user, $account);
    }

    protected function pages(): string
    {
        return 'learning';
    }
}
