<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Learning\Policies\LearningCenterPolicy;
use App\Domain\Learning\Queries\LearningAnalytics;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * How Partners use the Learning Center (decided 2026-12-14).
 */
class LearningAnalyticsController extends Controller
{
    public function index(Request $request, LearningAnalytics $analytics): Response
    {
        /** @var User $actor */
        $actor = $request->user();
        LearningCenterPolicy::authorize(LearningCenterPolicy::canView($actor));

        $period = $request->string('period')->toString();
        $period = in_array($period, LearningAnalytics::PERIODS, true) ? $period : '30';

        return Inertia::render('admin/learning-center/analytics', [
            'report' => Inertia::defer(fn () => $analytics->report($period)),
            'period' => $period,
            'periods' => LearningAnalytics::PERIODS,
        ]);
    }
}
