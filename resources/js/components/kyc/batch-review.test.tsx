// @vitest-environment jsdom

import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import BatchReview from '@/components/kyc/batch-review';
import type { KycBatchForReview } from '@/types';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({
    router: { post, on: vi.fn(() => () => {}) },
}));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, values?: Record<string, unknown>) =>
            values ? `${key} ${JSON.stringify(values)}` : key,
        locale: 'en',
    }),
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

const evidence = (slot: string, verdict: 'accepted' | 'rejected' | null) => ({
    requirement: 'passport',
    slot,
    kind: 'file' as const,
    document: `doc-${slot}`,
    name: `${slot}.jpg`,
    size_bytes: 2048,
    live: false,
    image: false,
    value_preview: null,
    verdict,
    note: verdict === 'rejected' ? 'Blurred.' : null,
});

const slot = (key: string, current: ReturnType<typeof evidence> | null) => ({
    key,
    label: `Slot ${key}`,
    instructions: null,
    required: true,
    evidence: 'image' as const,
    mimes: ['image/jpeg'],
    max_kb: 2048,
    value_label: null,
    sensitive: false,
    current,
});

function batch(
    overrides: Partial<KycBatchForReview['review']> = {},
): KycBatchForReview {
    return {
        name: 'Identity',
        description: null,
        version: 3,
        editable: false,
        complete: false,
        missing: [],
        selfie: null,
        groups: [
            {
                key: 'identity',
                kind: 'identity',
                name: 'Identity document',
                description: null,
                rule: 'all',
                choose: false,
                selector_label: null,
                selected: ['passport'],
                status: 'in_progress',
                required: true,
                needed: 1,
                done: 0,
                offered: 1,
                satisfied: false,
                options: [
                    {
                        key: 'passport',
                        name: 'Passport',
                        instructions: null,
                        required: true,
                        chosen: true,
                        complete: false,
                        provided: 0,
                        total: 2,
                        has_draft: false,
                        locked: false,
                        slots: [
                            slot('front', evidence('front', null)),
                            slot('back', evidence('back', 'rejected')),
                        ],
                    },
                ],
            },
        ],
        review: {
            problems: ['Identity — Passport: Slot front — not reviewed yet'],
            corrections: ['Identity — Passport — Slot back: Blurred.'],
            awaits_review: true,
            can_judge: true,
            can_open_documents: true,
            can_view_sensitive: false,
            ...overrides,
        },
    };
}

let container: HTMLDivElement;
let root: Root;

function mount(value: KycBatchForReview): HTMLDivElement {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);

    act(() => {
        root.render(
            <BatchReview
                batch={value}
                verdictUrl="/verdicts"
                documentUrl={(id) => `/documents/${id}`}
                revealUrl={() => '/reveal'}
            />,
        );
    });

    return container;
}

const button = (view: HTMLElement, label: string) =>
    [...view.querySelectorAll('button')].find((one) =>
        one.textContent?.includes(label),
    );

beforeEach(() => post.mockReset());

afterEach(() => {
    act(() => root.unmount());
    container.remove();
});

describe('BatchReview', () => {
    it('counts what is left to review in figure cards, and says what the applicant will be told', () => {
        const view = mount(batch());
        const text = view.textContent ?? '';
        // Each figure card is a label (with its one action beside it) over
        // the figure, so read the pairs rather than the run of text.
        const figures = Object.fromEntries(
            [...view.querySelectorAll('dl dt')].map((term) => [
                term.querySelector('span')?.textContent ?? '',
                term.nextElementSibling?.textContent ?? '',
            ]),
        );

        // One not yet reviewed, none accepted, one sent back: no list of small print.
        expect(figures['kyc.review_ui.figures.to_review']).toBe('1');
        expect(figures['kyc.review_ui.figures.sent_back']).toBe('1');
        expect(text).not.toContain('not reviewed yet');
        expect(text).toContain('Identity — Passport — Slot back: Blurred.');
    });

    it('fetches a file only when it is opened, and only from the authorised document route', () => {
        const view = mount(batch());

        // Nothing on the page points at the file until a reviewer opens it:
        // each opening is recorded (§7.5).
        expect(
            document.querySelector(
                '[src^="/documents/"], [href^="/documents/"]',
            ),
        ).toBeNull();

        act(() => {
            button(view, 'kyc.detail.view')?.click();
        });

        const viewer = document.querySelector(
            '[data-test="kyc-document-viewer"]',
        );

        expect(viewer?.querySelector('img, iframe')?.getAttribute('src')).toBe(
            '/documents/doc-front',
        );
        expect(
            viewer?.querySelector('a[target="_blank"]')?.getAttribute('href'),
        ).toBe('/documents/doc-front');
    });

    it('accepts a document as one thing: every side in one request', () => {
        const view = mount(batch());

        // One Accept for the document, not one per side.
        expect(
            [...view.querySelectorAll('[data-test="kyc-review-accept"]')]
                .length,
        ).toBe(1);

        act(() => {
            (
                view.querySelector(
                    '[data-test="kyc-review-accept"]',
                ) as HTMLButtonElement
            ).click();
        });

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/verdicts');
        expect(post.mock.calls[0][1]).toEqual({
            verdicts: [
                { requirement: 'passport', slot: 'front', status: 'accepted' },
                { requirement: 'passport', slot: 'back', status: 'accepted' },
            ],
        });
    });

    it('sends both sides back together, with one ready-made note', () => {
        const fresh = batch();
        fresh.groups[0].options[0].slots = [
            slot('front', evidence('front', null)),
            slot('back', evidence('back', null)),
        ];
        const view = mount(fresh);

        act(() => {
            button(view, 'kyc.review_ui.reject')?.click();
        });

        const reasons = view.querySelector(
            '[data-test="kyc-review-reject"] select',
        ) as HTMLSelectElement;

        act(() => {
            reasons.value = 'photo_blurred';
            reasons.dispatchEvent(new Event('change', { bubbles: true }));
        });

        act(() => {
            button(view, 'kyc.review_ui.confirm_reject')?.click();
        });

        expect(post.mock.calls[0][1]).toEqual({
            verdicts: [
                {
                    requirement: 'passport',
                    slot: 'front',
                    status: 'rejected',
                    note: 'reasons.items.photo_blurred',
                },
                {
                    requirement: 'passport',
                    slot: 'back',
                    status: 'rejected',
                    note: 'reasons.items.photo_blurred',
                },
            ],
        });
    });

    it('sends an item back with the default note when nothing is chosen', () => {
        const fresh = batch();
        fresh.groups[0].options[0].slots = [
            slot('front', evidence('front', null)),
        ];
        const view = mount(fresh);

        act(() => {
            button(view, 'kyc.review_ui.reject')?.click();
        });

        // The default is what the empty choice says, and the server fills it in.
        expect(
            view.querySelector('[data-test="kyc-review-reject"] option')
                ?.textContent,
        ).toBe('reasons.sent_back.kyc_item');
        expect(button(view, 'kyc.review_ui.confirm_reject')?.disabled).toBe(
            false,
        );

        act(() => {
            button(view, 'kyc.review_ui.confirm_reject')?.click();
        });

        expect(post.mock.calls[0][1]).toEqual({
            verdicts: [
                { requirement: 'passport', slot: 'front', status: 'rejected' },
            ],
        });
    });

    it('offers no controls to someone who may not review', () => {
        const view = mount(batch({ can_judge: false }));

        expect(button(view, 'kyc.review_ui.accept')).toBeUndefined();
        expect(button(view, 'kyc.review_ui.reject')).toBeUndefined();
    });

    it('on an account page, only shows what was sent, each file with its download (D130)', () => {
        container = document.createElement('div');
        document.body.appendChild(container);
        root = createRoot(container);

        act(() => {
            root.render(
                <BatchReview
                    readOnly
                    batch={batch({ can_judge: false })}
                    verdictUrl=""
                    documentUrl={(id) => `/documents/${id}`}
                    downloadUrl={(id) => `/downloads/${id}`}
                    revealUrl={() => '/reveal'}
                />,
            );
        });

        const text = container.textContent ?? '';

        // No review figures and nothing to decide; the files themselves stay.
        expect(text).not.toContain('kyc.review_ui.figures.to_review');
        expect(button(container, 'kyc.review_ui.accept')).toBeUndefined();
        expect(
            container.querySelector('a[href="/downloads/doc-front"]'),
        ).not.toBeNull();
    });

    it('shows no file link to someone who may not open documents', () => {
        const view = mount(batch({ can_open_documents: false }));

        expect(view.querySelector('a[href^="/documents/"]')).toBeNull();
        expect(view.textContent).toContain('kyc.detail.documents_hidden');
    });
});
