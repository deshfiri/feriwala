export type OnboardingStepState = 'done' | 'current' | 'blocked' | 'upcoming';

export type OnboardingStep = {
    key: string;
    label: string;
    position: number;
    state: OnboardingStepState;
};

export type OnboardingAction = {
    label: string;
    /** Resolved server-side — a route name here would be a relative 404. */
    url: string;
};

/** What the top of every onboarding page shows: the stepper, and what to do next. */
export type OnboardingOutline = {
    steps: OnboardingStep[];
    action: OnboardingAction | null;
};

export type OnboardingProgress = {
    is_complete: boolean;
    current_step: string;
    steps: OnboardingStep[];
    action: OnboardingAction | null;
    blocked_reason: string | null;
    /** The reviewer's message to the applicant. Never their internal note. */
    feedback: string | null;
    /**
     * The exact fields a reviewer asked to be fixed, each with its note
     * (D117). Empty unless a correction of the application is open.
     */
    corrections?: {
        key: string;
        section: 'personal' | 'business' | 'domain';
        label: string;
        note: string | null;
    }[];
    /** Submitted and waiting on Banij (D39); null otherwise. */
    pending?: {
        heading: string;
        body: string;
        note: string | null;
        invoice_url: string;
    } | null;
    status: {
        value: string;
        label: string;
        tone: 'success' | 'warning' | 'danger' | 'info' | 'neutral';
    };
    /**
     * The package Banij assigned and how it is paid for (D109); null when the
     * partner chose it themselves.
     */
    package?: {
        name: string | null;
        heading: string;
        body: string;
    } | null;
};
