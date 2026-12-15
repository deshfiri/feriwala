import { AlertTriangle, Check } from 'lucide-react';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { OnboardingStep, OnboardingStepState } from '@/types';

/**
 * The six-step activation stepper (§33.4).
 *
 * A blocked step is marked in place rather than pulled out into a banner, so
 * someone can see at a glance that it is their KYC needing attention and not
 * wonder which part of the process went wrong.
 *
 * State is never carried by colour alone — each step also has a shape and, for
 * the current and blocked ones, a text label (§33.9).
 */
export default function ActivationStepper({
    steps,
    className,
}: {
    steps: OnboardingStep[];
    className?: string;
}) {
    const { t } = useTranslation();

    /*
     * Below `md` the steps run down the card as a timeline, a line joining
     * each marker to the next: nine steps across a phone broke into rows
     * with a line running on to nothing at the end of each. From `md` they
     * are one row; up to `xl` the gaps are tighter so all nine still fit
     * beside the rail or on a tablet.
     */
    return (
        <ol
            className={cn(
                'flex flex-wrap items-start gap-x-2 gap-y-4',
                'max-md:flex-col max-md:flex-nowrap max-md:gap-y-0 md:max-xl:gap-x-1',
                className,
            )}
            aria-label={t('onboarding.stepper.aria_label')}
        >
            {steps.map((step, index) => (
                <li
                    key={step.key}
                    className="flex flex-1 items-start gap-2 max-md:flex-none max-md:flex-col max-md:gap-0.5 md:max-xl:gap-1"
                >
                    <div className="flex min-w-0 flex-1 flex-col items-center gap-1.5 text-center max-md:flex-none max-md:flex-row max-md:gap-3 max-md:text-start">
                        <StepMarker
                            state={step.state}
                            position={step.position}
                        />

                        <span
                            className={cn(
                                'text-xs leading-tight max-md:text-sm',
                                step.state === 'current' &&
                                    'text-foreground font-semibold',
                                step.state === 'blocked' &&
                                    'text-danger font-semibold',
                                step.state === 'done' &&
                                    'text-muted-foreground',
                                step.state === 'upcoming' &&
                                    'text-muted-foreground',
                            )}
                        >
                            {step.label}
                        </span>

                        {/* Announced to screen readers; the marker carries it visually. */}
                        <span className="sr-only">
                            {t(`onboarding.stepper.${step.state}`)}
                        </span>
                    </div>

                    {index < steps.length - 1 && (
                        <div
                            aria-hidden="true"
                            className={cn(
                                'mt-3.5 h-px min-w-4 flex-1',
                                'max-md:ms-[13.5px] max-md:mt-0 max-md:mb-0.5 max-md:h-3 max-md:w-px max-md:min-w-0 max-md:flex-none md:max-xl:min-w-2',
                                step.state === 'done'
                                    ? 'bg-success'
                                    : 'bg-border',
                            )}
                        />
                    )}
                </li>
            ))}
        </ol>
    );
}

function StepMarker({
    state,
    position,
}: {
    state: OnboardingStepState;
    position: number;
}) {
    const base =
        'flex size-7 shrink-0 items-center justify-center rounded-full border text-xs font-semibold';

    if (state === 'done') {
        return (
            <span className={cn(base, 'bg-success border-success text-white')}>
                <Check className="size-3.5" aria-hidden="true" />
            </span>
        );
    }

    if (state === 'blocked') {
        return (
            <span className={cn(base, 'bg-danger border-danger text-white')}>
                <AlertTriangle className="size-3.5" aria-hidden="true" />
            </span>
        );
    }

    if (state === 'current') {
        return (
            <span
                className={cn(base, 'border-brand text-brand bg-brand-subtle')}
            >
                {position}
            </span>
        );
    }

    return (
        <span
            className={cn(base, 'border-border text-muted-foreground bg-card')}
        >
            {position}
        </span>
    );
}
