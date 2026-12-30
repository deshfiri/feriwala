import type { CSSProperties } from 'react';
import { AlertTriangle, Check } from '@/components/icons';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { OnboardingStep, OnboardingStepState } from '@/types';

/**
 * The activation stepper (§33.4).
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
     * are one row of equal columns, the line drawn from one marker to the
     * next, so all nine fit in the onboarding column at any width.
     */
    return (
        <ol
            className={cn(
                'flex flex-col md:grid md:grid-cols-[repeat(var(--steps),minmax(0,1fr))]',
                className,
            )}
            style={{ '--steps': steps.length } as CSSProperties}
            aria-label={t('onboarding.stepper.aria_label')}
        >
            {steps.map((step, index) => (
                <li key={step.key} className="relative flex flex-col">
                    <div className="flex items-center gap-3 md:flex-col md:gap-1.5 md:px-1 md:text-center">
                        <StepMarker
                            state={step.state}
                            position={step.position}
                        />

                        <span
                            className={cn(
                                'text-sm leading-tight md:text-xs',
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
                                'my-0.5 ms-[13.5px] h-3 w-px',
                                'md:absolute md:start-[calc(50%+1.25rem)] md:end-[calc(-50%+1.25rem)] md:top-3.5 md:my-0 md:ms-0 md:h-px md:w-auto',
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
