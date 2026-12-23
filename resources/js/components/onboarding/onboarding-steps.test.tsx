// @vitest-environment jsdom

import { render } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { OnboardingStep } from '@/types';

const shared: { onboarding: { steps: OnboardingStep[] } | null } = {
    onboarding: null,
};

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: shared }),
}));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, values?: Record<string, unknown>) =>
            values ? `${key} ${JSON.stringify(values)}` : key,
    }),
}));

const { default: OnboardingSteps } = await import('./onboarding-steps');

const steps: OnboardingStep[] = [
    { key: 'registration', label: 'Register', position: 1, state: 'done' },
    { key: 'kyc', label: 'Identity', position: 2, state: 'current' },
    { key: 'review', label: 'Submit', position: 3, state: 'upcoming' },
];

describe('the progress bar at the top of an onboarding page', () => {
    it('shows nothing once the account is no longer being set up', () => {
        shared.onboarding = null;
        const { container } = render(<OnboardingSteps />);

        expect(container.innerHTML).toBe('');
    });

    it('takes the shared steps, and on a phone says the step it is on', () => {
        shared.onboarding = { steps };
        const { container, getByText } = render(<OnboardingSteps />);

        // Kept in place, not turned to bars, while the next step loads.
        expect(
            container
                .querySelector('[data-test="onboarding-steps"]')
                ?.getAttribute('data-stays'),
        ).toBe('onboarding-steps');
        expect(
            getByText('onboarding.stepper.position {"current":2,"total":3}'),
        ).toBeTruthy();
        // The whole list is still there, for wider screens and screen readers.
        expect(container.querySelectorAll('ol > li')).toHaveLength(3);
    });
});
