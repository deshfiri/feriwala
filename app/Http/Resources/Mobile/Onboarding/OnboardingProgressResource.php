<?php

namespace App\Http\Resources\Mobile\Onboarding;

use App\Domain\Account\OnboardingProgress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where the account is in the activation funnel (§33.4), as
 * {@see OnboardingProgress} works it out — the same words
 * the web stepper uses.
 *
 * @property array<string, mixed> $resource
 */
class OnboardingProgressResource extends JsonResource
{
    /**
     * The mobile screen each web address stands for. The web's `action.url` is a
     * path the app cannot open, so it is translated to a name the app can route on.
     *
     * @var array<string, string>
     */
    protected const SCREENS = [
        'verification.mobile' => 'mobile_verification',
        'verification.notice' => 'email_verification',
        'kyc.create' => 'kyc',
        'packages.index' => 'packages',
        'checkout.show' => 'checkout',
        // The application, onboarding v2 (D39).
        'onboarding.details.edit' => 'personal_details',
        'onboarding.business.edit' => 'business_setup',
        'onboarding.review.show' => 'review',
    ];

    /**
     * @return array{
     *     is_complete: bool,
     *     current_step: string,
     *     steps: list<array{key: string, label: string, position: int, state: string}>,
     *     action: array{label: string, screen: string|null}|null,
     *     blocked_reason: string|null,
     *     feedback: string|null,
     *     pending: array{heading: string, body: string, note: string|null}|null,
     *     status: array{value: string, label: string, tone: string},
     *     package: array{name: string|null, heading: string, body: string}|null
     * }
     */
    public function toArray(Request $request): array
    {
        /** @var array{is_complete: bool, current_step: string, steps: list<array{key: string, label: string, position: int, state: string}>, action: array{label: string, url: string}|null, blocked_reason: string|null, feedback: string|null, corrections?: list<array{key: string, section: string, label: string, note: string|null}>, pending?: array{heading: string, body: string, note: string|null}|null, status: array{value: string, label: string, tone: string}, package?: array{name: string|null, heading: string, body: string}|null} $progress */
        $progress = $this->resource;

        return [
            /** True once the account is activated. */
            'is_complete' => $progress['is_complete'],
            /** Key of the step the account is on. */
            'current_step' => $progress['current_step'],
            /** Every step in order. `state` is `done`, `current`, `blocked` or `upcoming`. */
            'steps' => array_map(fn (array $step) => [
                'key' => $step['key'],
                'label' => $step['label'],
                'position' => $step['position'],
                'state' => $step['state'],
            ], $progress['steps']),
            /** The single next thing to do, or null when there is only waiting. `screen` is one of `mobile_verification`, `email_verification`, `packages`, `checkout`, `kyc`, `personal_details`, `business_setup`, `review`. */
            'action' => $progress['action'] === null ? null : [
                'label' => $progress['action']['label'],
                'screen' => $this->screenFor($progress['action']['url']),
            ],
            /** Why the account cannot proceed, in the applicant's own words. */
            'blocked_reason' => $progress['blocked_reason'],
            /** The reviewer's message to the applicant, never the internal note. */
            'feedback' => $progress['feedback'],
            /**
             * The exact fields a reviewer asked to be fixed, each with its note
             * (D117). Empty unless a correction of the application is open.
             * `section` is `personal`, `business` or `domain`.
             */
            'corrections' => array_map(fn (array $field) => [
                'key' => $field['key'],
                'section' => $field['section'],
                'label' => $field['label'],
                'note' => $field['note'],
            ], $progress['corrections'] ?? []),
            /** Submitted and waiting on Banij (D39): the message, with its 24–48 hour estimate; null otherwise. */
            'pending' => ($progress['pending'] ?? null) === null ? null : [
                'heading' => $progress['pending']['heading'],
                'body' => $progress['pending']['body'],
                'note' => $progress['pending']['note'],
            ],
            'status' => [
                'value' => $progress['status']['value'],
                'label' => $progress['status']['label'],
                'tone' => $progress['status']['tone'],
            ],
            /** The package Banij assigned and how it is paid for (D109): shown so the partner knows why they were not asked to choose or pay. Null when they chose it themselves. */
            'package' => $progress['package'] ?? null,
        ];
    }

    protected function screenFor(string $url): ?string
    {
        foreach (self::SCREENS as $route => $screen) {
            if (route($route, absolute: false) === $url) {
                return $screen;
            }
        }

        return null;
    }
}
