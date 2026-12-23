// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { requests } from '@/test/fake-use-form';

vi.mock('@inertiajs/react', async () => {
    const { fakeUseForm } = await import('@/test/fake-use-form');

    return {
        useForm: fakeUseForm,
        usePage: () => ({ props: { translations: {} } }),
    };
});

const { default: SendBackPanel } = await import('./send-back-panel');

const options = {
    allowed: true,
    fields: [
        {
            key: 'legal_name',
            section: 'personal' as const,
            label: 'Legal name',
            reasons: 'correction_name',
        },
        {
            key: 'business_address',
            section: 'business' as const,
            label: 'Business address',
            reasons: 'correction_address',
        },
        {
            key: 'domain',
            section: 'domain' as const,
            label: 'Preferred domain',
            reasons: 'correction_domain',
        },
        {
            key: 'shop_category',
            section: 'business' as const,
            label: 'Shop category',
            reasons: 'correction_unknown',
        },
    ],
    kyc_sections: [
        {
            key: 'business_verification',
            name: 'Business Verification',
            documents: [
                { key: 'trade_licence', name: 'Trade licence' },
                { key: 'tin', name: 'TIN certificate' },
            ],
        },
    ],
};

describe('sending an application back (D117, D120)', () => {
    beforeEach(() => {
        requests.length = 0;
    });

    it('sends exactly the ticked fields and single documents, each with a ready-made reason and a note', () => {
        render(
            <SendBackPanel
                accountId="01ACCOUNT"
                options={options}
                open
                onClose={() => {}}
            />,
        );

        const send = screen.getByRole('button', {
            name: 'activation.send_back.submit',
        });

        // Nothing ticked: nothing to send.
        expect(send).toBeDisabled();

        // A ready-made reason comes already chosen, and a note goes after it.
        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Business address' }),
        );
        expect(
            screen.getByRole('combobox', {
                name: 'activation.send_back.reason_for',
            }),
        ).toHaveValue('address_incomplete');
        fireEvent.change(
            screen.getByRole('textbox', {
                name: 'activation.send_back.note_for',
            }),
            { target: { value: 'No house number.' } },
        );

        // Only a note of the reviewer's own.
        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Preferred domain' }),
        );
        fireEvent.change(
            screen.getAllByRole('combobox', {
                name: 'activation.send_back.reason_for',
            })[1],
            { target: { value: '' } },
        );
        fireEvent.change(
            screen.getAllByRole('textbox', {
                name: 'activation.send_back.note_for',
            })[1],
            { target: { value: 'Pick a shorter one.' } },
        );

        // One document on its own, not the whole part.
        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Trade licence' }),
        );

        expect(send).toBeEnabled();
        fireEvent.click(send);

        expect(requests).toHaveLength(1);
        expect(requests[0].url).toContain(
            '/admin/activations/01ACCOUNT/send-back',
        );
        expect(requests[0].method).toBe('post');
        expect(requests[0].payload).toMatchObject({
            fields: {
                business_address:
                    'reasons.items.address_incomplete No house number.',
                domain: 'Pick a shorter one.',
            },
            kyc_documents: { trade_licence: 'reasons.items.photo_blurred' },
        });
        expect(
            (requests[0].payload as { kyc_documents: object }).kyc_documents,
        ).not.toHaveProperty('tin');
    });

    it('offers a field added later with the general reasons, the same way', () => {
        render(
            <SendBackPanel
                accountId="01ACCOUNT"
                options={options}
                open
                onClose={() => {}}
            />,
        );

        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Shop category' }),
        );
        expect(
            screen.getByRole('combobox', {
                name: 'activation.send_back.reason_for',
            }),
        ).toHaveValue('detail_incomplete');
        fireEvent.click(
            screen.getByRole('button', { name: 'activation.send_back.submit' }),
        );

        expect(requests[0].payload).toMatchObject({
            fields: { shop_category: 'reasons.items.detail_incomplete' },
        });
    });

    it('forgets a field when it is unticked', () => {
        render(
            <SendBackPanel
                accountId="01ACCOUNT"
                options={options}
                open
                onClose={() => {}}
            />,
        );

        const legalName = screen.getByRole('checkbox', { name: 'Legal name' });
        fireEvent.click(legalName);
        fireEvent.click(legalName);

        expect(
            screen.getByRole('button', { name: 'activation.send_back.submit' }),
        ).toBeDisabled();
    });
});
