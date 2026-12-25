// @vitest-environment jsdom

import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
    router: { on: vi.fn(() => () => {}) },
}));

const { default: CouponFormSidebar, CouponFormSection } =
    await import('./coupon-form-sidebar');

function panel(props: Partial<Parameters<typeof CouponFormSidebar>[0]> = {}) {
    const onSubmit = vi.fn();
    const onClose = vi.fn();

    render(
        <CouponFormSidebar
            open
            onClose={onClose}
            editing={false}
            dirty={false}
            processing={false}
            errors={{}}
            onSubmit={onSubmit}
            {...props}
        >
            <CouponFormSection title="Details" optional>
                <input aria-label="Code" />
            </CouponFormSection>
        </CouponFormSidebar>,
    );

    return { onSubmit, onClose, dialog: screen.getByRole('dialog') };
}

describe('coupon form side panel', () => {
    it('makes a new coupon with Create, and changes one with Save changes', () => {
        const { onSubmit, dialog } = panel();

        expect(
            within(dialog).getByText('common.coupon_form.create_title'),
        ).toBeInTheDocument();
        expect(
            within(dialog).getByText('common.coupon_form.optional'),
        ).toBeInTheDocument();
        fireEvent.click(
            within(dialog).getByRole('button', {
                name: 'common.coupon_form.create',
            }),
        );
        expect(onSubmit).toHaveBeenCalledTimes(1);
    });

    it('says Save changes for a coupon being changed', () => {
        const { dialog } = panel({ editing: true, description: 'EID10' });

        expect(
            within(dialog).getByText('common.coupon_form.edit_title'),
        ).toBeInTheDocument();
        expect(within(dialog).getByText('EID10')).toBeInTheDocument();
        expect(
            within(dialog).getByRole('button', {
                name: 'common.coupon_form.save',
            }),
        ).toBeInTheDocument();
    });

    it('cannot be sent twice or closed while it saves', () => {
        const { onSubmit, onClose, dialog } = panel({ processing: true });
        const save = within(dialog).getByRole('button', {
            name: /common\.coupon_form\.create/,
        });

        expect(save).toBeDisabled();
        expect(
            within(dialog).getByRole('button', {
                name: 'common.coupon_form.cancel',
            }),
        ).toBeDisabled();
        fireEvent.submit(save.closest('form')!);
        fireEvent.keyDown(dialog, { key: 'Escape' });

        expect(onSubmit).not.toHaveBeenCalled();
        expect(onClose).not.toHaveBeenCalled();
    });

    it('says when fields need a change', () => {
        const { dialog } = panel({ errors: { code: 'Taken.' } });

        expect(
            within(dialog).getByText('common.coupon_form.errors'),
        ).toBeInTheDocument();
    });
});
