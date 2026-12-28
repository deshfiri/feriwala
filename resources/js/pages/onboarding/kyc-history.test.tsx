// @vitest-environment jsdom

import { render } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { KycHistoryRound } from '@/types';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        // Not setting up an account: no stepper at the top.
        usePage: () => ({ props: { onboarding: null } }),
        Link: ({ href, children }: { href: string; children?: unknown }) =>
            createElement('a', { href }, children as never),
    };
});

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, values?: Record<string, unknown>) =>
            values ? `${key} ${JSON.stringify(values)}` : key,
        locale: 'en',
    }),
}));

const { default: KycHistory } = await import('./kyc-history');

const CARD = '[data-test="kyc-history-verification"]';

const round = (overrides: Partial<KycHistoryRound> = {}): KycHistoryRound => ({
    id: 'round-1',
    status: 'approved',
    status_label: 'Approved',
    status_tone: 'success',
    is_editable: false,
    opened_at: '2026-12-05T10:00:00+06:00',
    submitted_at: '2026-12-05T11:00:00+06:00',
    reviewed_at: '2026-12-05T12:00:00+06:00',
    deadline_at: null,
    days_remaining: null,
    is_overdue: false,
    was_requested: false,
    instructions: null,
    verifications: [
        {
            key: 'identity',
            name: 'Identity Verification',
            kind: 'identity',
            detail: 'National ID',
            is_required: true,
            status: 'verified',
            feedback: [],
        },
        {
            key: 'business',
            name: 'Business Verification',
            kind: 'business',
            detail: 'Trade Licence · TIN',
            is_required: true,
            status: 'verified',
            feedback: [],
        },
    ],
    feedback: [],
    ...overrides,
});

describe('the verification history', () => {
    it('shows each verification on its own, with the document given, never one "Verification"', () => {
        const { container } = render(<KycHistory rounds={[round()]} />);

        const cards = container.querySelectorAll(CARD);
        expect(cards).toHaveLength(2);
        expect(cards[0].textContent).toContain('Identity Verification');
        expect(cards[0].textContent).toContain('National ID');
        expect(cards[0].textContent).toContain('kyc.history.status.verified');
        expect(cards[1].textContent).toContain('Business Verification');
        expect(cards[1].textContent).toContain('Trade Licence · TIN');
    });

    it('marks identity and business each with their own icon tile', () => {
        const { container } = render(<KycHistory rounds={[round()]} />);
        const tiles = [
            ...container.querySelectorAll(
                '[data-test="kyc-verification-icon"]',
            ),
        ];

        expect(tiles).toHaveLength(2);
        expect(tiles[0].className).toContain('bg-brand-subtle');
        expect(tiles[0].querySelector('svg')?.getAttribute('class')).toContain(
            'id-card',
        );
        expect(tiles[1].className).toContain('bg-info-subtle');
        expect(tiles[1].querySelector('svg')?.getAttribute('class')).toContain(
            'building',
        );
    });

    it('gives identity its own icon when the group began under another name', () => {
        const [first] = round().verifications;
        const { container } = render(
            <KycHistory
                rounds={[
                    round({
                        verifications: [
                            { ...first, key: 'personal_information' },
                        ],
                    }),
                ]}
            />,
        );

        expect(
            container
                .querySelector('[data-test="kyc-verification-icon"] svg')
                ?.getAttribute('class'),
        ).toContain('id-card');
    });

    it('says a verification is with the team while the round is under review', () => {
        const { container } = render(
            <KycHistory
                rounds={[
                    round({
                        status: 'under_review',
                        status_label: 'Under review',
                        status_tone: 'info',
                        reviewed_at: null,
                        verifications: [
                            {
                                key: 'identity',
                                name: 'Identity Verification',
                                kind: 'identity',
                                detail: 'Passport',
                                is_required: true,
                                status: 'supplied',
                                feedback: [],
                            },
                        ],
                    }),
                ]}
            />,
        );

        expect(container.querySelector(CARD)?.textContent).toContain(
            'Under review',
        );
    });

    it('gives the reason inside the card of the verification it is about', () => {
        const [identity, business] = round().verifications;
        const { container } = render(
            <KycHistory
                rounds={[
                    round({
                        verifications: [
                            {
                                ...identity,
                                status: 'sent_back',
                                feedback: ['Live selfie: Take a clear selfie'],
                            },
                            business,
                        ],
                    }),
                ]}
            />,
        );

        const cards = container.querySelectorAll(CARD);
        expect(cards[0].textContent).toContain('kyc.history.reason');
        expect(cards[0].textContent).toContain('Take a clear selfie');
        expect(cards[1].textContent).not.toContain('Take a clear selfie');
        expect(
            container.querySelectorAll('[data-test="kyc-history-feedback"]'),
        ).toHaveLength(1);
    });
});
