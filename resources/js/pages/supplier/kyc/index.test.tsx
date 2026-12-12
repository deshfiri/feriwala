// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

const translations = {
    supplier: {
        kyc: {
            title: 'Application & KYC',
            description: 'Upload the documents we need.',
            documents: 'Documents',
            no_documents: 'No documents uploaded yet.',
            document_type: 'Document type',
            file: 'File',
            upload: 'Upload document',
            submit: 'Submit for review',
            submit_help: 'Once submitted, your documents cannot be changed.',
            locked: 'This submission is being reviewed and is read-only.',
            feedback: 'Reviewer feedback',
            history: 'Earlier submissions',
            accepted: 'Choose an item below.',
            required: 'Required',
            optional: 'Optional',
            provided: 'Provided',
            value: 'Value',
            save: 'Save',
        },
    },
};

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Head: () => null,
        Form: ({
            children,
        }: {
            children: (state: Record<string, unknown>) => unknown;
        }) =>
            createElement(
                'form',
                null,
                children({
                    processing: false,
                    errors: {},
                    progress: null,
                }) as never,
            ),
        usePage: () => ({ props: { translations, locale: { current: 'en' } } }),
    };
});

const { default: SupplierKyc } = await import('./index');

type Document = {
    id: string;
    type: string;
    label: string;
    original_name: string;
    size_bytes: number;
    mime_type: string;
};

type Round = {
    id: string;
    status: string;
    status_label: string;
    is_editable: boolean;
    decision_note: string | null;
    submitted_at: string | null;
    documents: Document[];
};

const round = (overrides: Partial<Round> = {}): Round => ({
    id: 'round-1',
    status: 'draft',
    status_label: 'Draft',
    is_editable: true,
    decision_note: null,
    submitted_at: null,
    documents: [],
    ...overrides,
});

function requirement(
    key: string,
    name: string,
    batch: {
        key: string;
        name: string;
        description: string | null;
    } | null = null,
) {
    return {
        batch,
        key,
        name,
        instructions: null,
        is_required: true,
        requires_file: true,
        requires_value: false,
        value_label: null,
        accepted_mime_types: ['application/pdf'],
        max_size_kb: 5120,
        uploaded: false,
        value_preview: null,
    };
}

const props = (r: Round) => ({
    supplier_status: 'kyc_pending',
    round: r,
    history: [],
    requirements: [
        requirement('trade_licence', 'Trade licence'),
        requirement('nid_front', 'NID (front)'),
    ],
});

const fileInputs = (container: HTMLElement) =>
    container.querySelectorAll('input[type="file"]').length;

const licence = {
    id: 'd1',
    type: 'trade_licence',
    label: 'Trade licence',
    original_name: 'licence.pdf',
    size_bytes: 2048,
    mime_type: 'application/pdf',
};

/**
 * The Supplier's KYC screen (D25, P13-7), drawn as a partner's: a card per
 * document with its badge, and one submit that waits for everything required.
 * A submitted round is read-only until a reviewer asks for a correction.
 */
describe('the supplier KYC screen', () => {
    it('lets an applicant upload each document, but not submit while any required one is missing', () => {
        const { container } = render(<SupplierKyc {...props(round())} />);

        expect(fileInputs(container)).toBe(2);
        expect(screen.getAllByText('kyc.submission.missing')).toHaveLength(2);
        expect(
            screen.getByRole('button', { name: 'Submit for review' }),
        ).toBeDisabled();
    });

    it('lists each configured requirement by its own name', () => {
        render(<SupplierKyc {...props(round())} />);

        expect(screen.getByText('Trade licence')).toBeInTheDocument();
        expect(screen.getByText('NID (front)')).toBeInTheDocument();
    });

    it('marks what was uploaded, and lets the round be submitted once everything required is in', () => {
        const { unmount } = render(
            <SupplierKyc {...props(round({ documents: [licence] }))} />,
        );

        expect(screen.getAllByText('kyc.submission.provided')).toHaveLength(1);
        expect(
            screen.getByRole('button', { name: 'Submit for review' }),
        ).toBeDisabled();

        unmount();

        render(
            <SupplierKyc
                {...props(
                    round({
                        documents: [
                            licence,
                            {
                                ...licence,
                                id: 'd2',
                                type: 'nid_front',
                                original_name: 'nid.pdf',
                            },
                        ],
                    }),
                )}
            />,
        );

        expect(screen.getAllByText('kyc.submission.provided')).toHaveLength(2);
        expect(
            screen.getByRole('button', { name: 'Submit for review' }),
        ).toBeEnabled();
    });

    it('is read-only once submitted, with no upload or submit control', () => {
        const { container } = render(
            <SupplierKyc
                {...props(
                    round({
                        status: 'under_review',
                        status_label: 'Under review',
                        is_editable: false,
                    }),
                )}
            />,
        );

        expect(
            screen.getByText(
                'This submission is being reviewed and is read-only.',
            ),
        ).toBeInTheDocument();
        expect(fileInputs(container)).toBe(0);
        expect(
            screen.queryByRole('button', { name: 'Submit for review' }),
        ).not.toBeInTheDocument();
    });

    it("shows the reviewer's feedback and reopens the form for a correction", () => {
        const { container } = render(
            <SupplierKyc
                {...props(
                    round({
                        status: 'correction_required',
                        status_label: 'Correction required',
                        decision_note: 'The licence scan is blurry.',
                    }),
                )}
            />,
        );

        expect(
            screen.getByText('The licence scan is blurry.'),
        ).toBeInTheDocument();
        expect(fileInputs(container)).toBeGreaterThan(0);
    });

    it('groups what is asked for under its batch, all on one form', () => {
        const identity = {
            key: 'identity',
            name: 'Identity verification',
            description: 'Prove who you are.',
        };
        const business = {
            key: 'business',
            name: 'Business verification',
            description: null,
        };

        render(
            <SupplierKyc
                {...props(round())}
                requirements={[
                    requirement('nid_front', 'NID (front)', identity),
                    requirement('selfie', 'Selfie', identity),
                    requirement('trade_licence', 'Trade licence', business),
                ]}
            />,
        );

        expect(
            screen.getByRole('heading', { name: 'Identity verification' }),
        ).toBeInTheDocument();
        expect(
            screen.getByRole('heading', { name: 'Business verification' }),
        ).toBeInTheDocument();
        expect(screen.getByText('Prove who you are.')).toBeInTheDocument();

        // One submit for the lot, not one per batch.
        expect(
            screen.getAllByRole('button', { name: 'Submit for review' }),
        ).toHaveLength(1);
    });

    it('draws no group heading for a requirement that has no batch', () => {
        render(<SupplierKyc {...props(round())} />);

        expect(
            screen.queryByRole('heading', { level: 3 }),
        ).not.toBeInTheDocument();
    });
});
