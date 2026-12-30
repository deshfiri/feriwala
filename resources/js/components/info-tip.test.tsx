// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it, vi } from 'vitest';
import FormField from '@/components/forms/form-field';
import InfoTip from '@/components/info-tip';
import SectionCard from '@/components/section-card';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

const text = 'Goes to the vendor on the next payout.';

describe('the info mark', () => {
    it('is named by its own text, so nothing has to be opened to hear it', () => {
        render(<InfoTip text={text} />);

        expect(screen.getByRole('button', { name: text })).toBeVisible();
        expect(screen.queryByRole('tooltip')).toBeNull();
    });

    it('opens on hover', async () => {
        render(<InfoTip text={text} />);

        await userEvent.setup().hover(screen.getByRole('button'));

        expect(await screen.findByRole('tooltip')).toHaveTextContent(text);
    });

    it('opens on focus from the keyboard', async () => {
        render(<InfoTip text={text} />);

        await userEvent.setup().tab();

        expect(screen.getByRole('button')).toHaveFocus();
        expect(await screen.findByRole('tooltip')).toHaveTextContent(text);
    });

    it('opens on a press, since a phone has no hover, and closes on Escape', async () => {
        render(<InfoTip text={text} />);

        fireEvent.click(screen.getByRole('button'));
        expect(await screen.findByRole('tooltip')).toHaveTextContent(text);

        await userEvent.setup().keyboard('{Escape}');
        expect(screen.queryByRole('tooltip')).toBeNull();
    });

    it('never submits the form it sits in', () => {
        const submit = vi.fn((event: React.FormEvent) =>
            event.preventDefault(),
        );
        render(
            <form onSubmit={submit}>
                <InfoTip text={text} />
            </form>,
        );

        fireEvent.click(screen.getByRole('button'));

        expect(submit).not.toHaveBeenCalled();
    });
});

describe('where the info mark is drawn', () => {
    it('sits beside a field label without becoming part of its name, and still describes the field', () => {
        render(
            <FormField label="Payout day" info={text}>
                {(field) => <input {...field} />}
            </FormField>,
        );

        const input = screen.getByRole('textbox', { name: 'Payout day' });

        expect(input).toHaveAccessibleDescription(text);
        expect(screen.getByRole('button', { name: text })).toBeVisible();
    });

    it('sits beside a card title, outside the heading', () => {
        render(
            <SectionCard title="Payouts" info={text}>
                <p>Body</p>
            </SectionCard>,
        );

        expect(
            screen.getByRole('heading', { name: 'Payouts' }),
        ).toBeInTheDocument();
        expect(screen.getByRole('button', { name: text })).toBeVisible();
    });
});
