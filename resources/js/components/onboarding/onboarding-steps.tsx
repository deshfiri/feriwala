import { usePage } from '@inertiajs/react';
import ActivationStepper from '@/components/onboarding/activation-stepper';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { OnboardingStep } from '@/types';

/**
 * The progress bar at the top of every onboarding page, above the page's own
 * title (Project Owner, 2026-12-23: "the progress bar will be in the top, and
 * everything will be bottom of that"). The steps come shared from the server
 * on those pages only, so it shows nothing once the account is active.
 *
 * On a phone it is the short form, as an app shows it: the step it is on and
 * a bar of nine parts, so the page's own content is not pushed below the fold
 * by a long list (Project Owner, 2026-12-23).
 */
export default function OnboardingSteps({
    steps,
}: {
    /** The page's own copy of the steps, where it has one. */
    steps?: OnboardingStep[];
}) {
    const { t } = useTranslation();
    const shared = usePage().props.onboarding?.steps;
    const shown = steps ?? shared;

    if (!shown || shown.length === 0) {
        return null;
    }

    const current =
        shown.find(
            (step) => step.state === 'current' || step.state === 'blocked',
        ) ?? shown[shown.length - 1];

    return (
        <div
            className="bg-card border-border rounded-xl border p-4 shadow-sm sm:p-5"
            // The same on every step: kept as it is while the next step
            // loads, rather than turned to bars and back.
            data-stays="onboarding-steps"
            data-test="onboarding-steps"
        >
            <div className="space-y-2.5 md:hidden" aria-hidden="true">
                <div className="flex items-baseline justify-between gap-3">
                    <span
                        className={cn(
                            'text-sm font-semibold',
                            current.state === 'blocked' && 'text-danger',
                        )}
                    >
                        {current.label}
                    </span>
                    <span className="text-muted-foreground text-sm tabular-nums">
                        {t('onboarding.stepper.position', {
                            current: current.position,
                            total: shown.length,
                        })}
                    </span>
                </div>
                <div className="flex gap-1">
                    {shown.map((step) => (
                        <span
                            key={step.key}
                            className={cn(
                                'h-1.5 flex-1 rounded-full',
                                step.state === 'done' && 'bg-success',
                                step.state === 'current' && 'bg-brand',
                                step.state === 'blocked' && 'bg-danger',
                                step.state === 'upcoming' && 'bg-border',
                            )}
                        />
                    ))}
                </div>
            </div>
            {/* The whole list stays for screen readers on a phone. */}
            <ActivationStepper steps={shown} className="max-md:sr-only" />
        </div>
    );
}
