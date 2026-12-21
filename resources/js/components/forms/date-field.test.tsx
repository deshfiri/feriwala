// @vitest-environment jsdom

import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import {
    cleanup,
    configure,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

configure({ testIdAttribute: 'data-test' });

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: { translations: {}, locale: { current: 'en' } },
    }),
}));

const { default: DateField } = await import('./date-field');

beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 11, 21, 23, 25));
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

const box = () => screen.getByTestId('when');
const dayButton = (value: string) =>
    document.querySelector<HTMLButtonElement>(`[data-day="${value}"]`)!;
const option = (key: string) =>
    document.querySelector<HTMLButtonElement>(`[data-option="${key}"]`)!;
const sent = (form: HTMLFormElement) => new FormData(form).get('when');

describe('a date box', () => {
    it('sends what the browser’s own box sent, and closes as a day is picked', () => {
        const onChange = vi.fn();
        const { container } = render(
            <form>
                <DateField name="when" data-test="when" onChange={onChange} />
            </form>,
        );

        fireEvent.click(box());
        fireEvent.click(dayButton('2026-12-25'));

        expect(onChange).toHaveBeenCalledExactlyOnceWith('2026-12-25');
        expect(sent(container.querySelector('form')!)).toBe('2026-12-25');
        expect(box()).toHaveTextContent('Dec 25, 2026');
        expect(screen.queryByTestId('date-panel')).toBeNull();
    });

    it('takes a time too, hour then minute, and stays open until Done', () => {
        const { container } = render(
            <form>
                <DateField name="when" data-test="when" time end />
            </form>,
        );
        const form = container.querySelector('form')!;

        fireEvent.click(box());
        fireEvent.click(dayButton('2026-12-31'));
        // An end is the end of its day.
        expect(sent(form)).toBe('2026-12-31T23:59');

        fireEvent.click(screen.getByLabelText(/^common.date_field.hour/));
        fireEvent.click(option('12'));
        // The minutes come next by themselves, by fives and by one either way,
        // then the days again.
        fireEvent.click(screen.getByLabelText('common.date_field.later'));
        expect(sent(form)).toBe('2026-12-31T12:00');
        fireEvent.click(screen.getByLabelText('common.date_field.earlier'));
        expect(sent(form)).toBe('2026-12-31T12:59');
        fireEvent.click(option('05'));
        // Twelve at night is the start of the day, twelve at noon its middle.
        expect(sent(form)).toBe('2026-12-31T12:05');
        expect(dayButton('2026-12-31')).toBeInTheDocument();
        fireEvent.click(screen.getByText('common.date_field.am'));
        expect(sent(form)).toBe('2026-12-31T00:05');

        fireEvent.click(screen.getByText('common.date_field.done'));
        expect(screen.queryByTestId('date-panel')).toBeNull();
        expect(sent(form)).toBe('2026-12-31T00:05');
    });

    it('sets to the moment it is pressed, however long it has been open', () => {
        const onChange = vi.fn();
        render(
            <DateField
                data-test="when"
                time
                value="2027-03-20T09:00"
                onChange={onChange}
            />,
        );

        fireEvent.click(box());
        vi.setSystemTime(new Date(2026, 11, 22, 0, 10));
        fireEvent.click(screen.getByText('common.date_field.now'));

        expect(onChange).toHaveBeenCalledExactlyOnceWith('2026-12-22T00:10');
        expect(dayButton('2026-12-22')).toHaveFocus();
    });

    it('does not offer to end something now', () => {
        render(<DateField data-test="when" time end />);

        fireEvent.click(box());

        expect(screen.queryByText('common.date_field.now')).toBeNull();
        expect(screen.getByText('common.date_field.done')).toBeInTheDocument();
    });

    it('offers only the days allowed', () => {
        render(
            <DateField data-test="when" min="2026-12-22" max="2026-12-24" />,
        );

        fireEvent.click(box());

        expect(dayButton('2026-12-21')).toBeDisabled();
        expect(dayButton('2026-12-22')).toBeEnabled();
        expect(dayButton('2026-12-25')).toBeDisabled();
        fireEvent.click(screen.getByTestId('date-heading'));
        expect(option('2026-11')).toBeDisabled();
        expect(option('2026-12')).toBeEnabled();
        fireEvent.click(option('2026-12'));
        expect(screen.getByText('common.date_field.today')).toBeDisabled();
    });

    it('goes straight to any month and year, and by the arrow keys', () => {
        const onChange = vi.fn();
        render(<DateField data-test="when" onChange={onChange} />);

        fireEvent.click(box());
        fireEvent.click(screen.getByTestId('date-heading'));
        expect(option('2026-12')).toHaveFocus();
        fireEvent.click(screen.getByTestId('date-heading'));
        // Twelve years to a page: 2020 to 2031, back to 1984 to 1995.
        [1, 2, 3].forEach(() =>
            fireEvent.click(screen.getByLabelText('common.date_field.earlier')),
        );
        fireEvent.click(option('1990'));
        fireEvent.click(option('1990-02'));
        expect(dayButton('1990-02-28')).toBeInTheDocument();

        fireEvent.keyDown(dayButton('1990-02-21'), { key: 'ArrowDown' });
        fireEvent.keyDown(dayButton('1990-02-28'), { key: 'ArrowRight' });
        expect(dayButton('1990-03-01')).toHaveFocus();
        fireEvent.click(dayButton('1990-03-01'));

        expect(onChange).toHaveBeenCalledWith('1990-03-01');
    });

    it('can be cleared, unless it is required', () => {
        const onChange = vi.fn();
        const { rerender } = render(
            <DateField value="2026-12-25" onChange={onChange} />,
        );

        fireEvent.click(
            screen.getByRole('button', { name: 'common.date_field.clear' }),
        );
        expect(onChange).toHaveBeenCalledWith('');

        rerender(<DateField value="2026-12-25" onChange={onChange} required />);
        expect(
            screen.queryByRole('button', { name: 'common.date_field.clear' }),
        ).toBeNull();
    });

    it('stops a form that needs it, and goes back when the form is cleared', () => {
        const { container } = render(
            <form>
                <DateField
                    name="when"
                    data-test="when"
                    defaultValue=""
                    required
                />
            </form>,
        );
        const form = container.querySelector('form')!;

        expect(form.checkValidity()).toBe(false);
        fireEvent.click(box());
        fireEvent.click(dayButton('2026-12-25'));
        expect(form.checkValidity()).toBe(true);

        fireEvent(form, new Event('reset'));
        expect(sent(form)).toBe('');
    });
});

it('is the only date box in Banij (owner, 2026-12-21)', () => {
    const root = join(process.cwd(), 'resources/js');
    const found = readdirSync(root, { recursive: true, encoding: 'utf8' })
        .filter((file) => /(?<!\.test)\.tsx$/.test(file))
        .filter((file) =>
            /<[iI]nput\b(?:(?!\/>)[\s\S])*?\btype="(?:date|datetime-local|time|month|week)"/.test(
                readFileSync(join(root, file), 'utf8').replace(
                    /\/\*[\s\S]*?\*\//g,
                    '',
                ),
            ),
        );

    expect(found).toEqual([]);
});
