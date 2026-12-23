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
        },
        {
            key: 'business_address',
            section: 'business' as const,
            label: 'Business address',
        },
        {
            key: 'domain',
            section: 'domain' as const,
            label: 'Preferred domain',
        },
    ],
    kyc_sections: [
        { key: 'business_verification', name: 'Business Verification' },
    ],
};

describe('sending an application back (D117)', () => {
    beforeEach(() => {
        requests.length = 0;
    });

    it('sends exactly the ticked fields and parts, each with its note', () => {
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

        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Business address' }),
        );
        fireEvent.change(
            screen.getByRole('textbox', {
                name: 'activation.send_back.note_for',
            }),
            { target: { value: 'No house number' } },
        );
        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Preferred domain' }),
        );
        fireEvent.click(
            screen.getByRole('checkbox', { name: 'Business Verification' }),
        );

        expect(send).toBeEnabled();
        fireEvent.click(send);

        expect(requests).toHaveLength(1);
        expect(requests[0].url).toContain(
            '/admin/activations/01ACCOUNT/send-back',
        );
        expect(requests[0].method).toBe('post');
        expect(requests[0].payload).toMatchObject({
            fields: { business_address: 'No house number', domain: '' },
            kyc_sections: { business_verification: '' },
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
