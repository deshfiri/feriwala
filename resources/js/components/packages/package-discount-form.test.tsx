// @vitest-environment jsdom

import {
    act,
    cleanup,
    configure,
    fireEvent,
    render,
    screen,
} from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Money } from '@/lib/money';
import type { DiscountedPackage } from './package-discount-form';

const sent = vi.fn();

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        usePage: () => ({
            props: {
                translations: {
                    package: {
                        offer: {
                            off: ':percent% OFF',
                            replaces: 'Replaces the discount on :packages.',
                            upgrade_from: 'Upgrade from :package',
                        },
                    },
                },
            },
        }),
        router: { on: vi.fn(() => () => {}) },
        useForm: <T extends Record<string, unknown>>(initial: T) => {
            const [data, setState] = React.useState(initial);
            const latest = React.useRef(data);
            const shape = React.useRef((now: T): unknown => now);
            latest.current = data;

            return {
                data,
                setData: (key: keyof T, value: unknown) =>
                    setState((now) => ({ ...now, [key]: value })),
                transform: (next: (now: T) => unknown) => {
                    shape.current = next;
                },
                errors: {},
                processing: false,
                isDirty: false,
                post: () => sent(shape.current(latest.current)),
            };
        },
    };
});

// The panel around the form is the coupon forms' own, tested with them.
vi.mock('@/components/ui/sheet', () => {
    const Part = ({ children }: { children?: ReactNode }) => (
        <div>{children}</div>
    );

    return {
        Sheet: Part,
        SheetContent: Part,
        SheetHeader: Part,
        SheetTitle: Part,
        SheetDescription: Part,
        SheetFooter: Part,
    };
});

// Choosing from a list is the picker's own business.
vi.mock('@/components/partner-picker', () => ({
    default: ({
        partners,
        value,
        onChange,
    }: {
        partners: { value: string; label: string }[];
        value: string[];
        onChange: (value: string[]) => void;
    }) => (
        <div data-test="picker" data-chosen={value.join()}>
            {partners.map((one) => (
                <button
                    key={one.value}
                    type="button"
                    onClick={() => onChange([...value, one.value])}
                >
                    {one.label}
                </button>
            ))}
        </div>
    ),
}));

configure({ testIdAttribute: 'data-test' });

const { default: PackageDiscountForm } =
    await import('./package-discount-form');

const money = (amount: string): Money => ({
    amount,
    currency: 'BDT',
    formatted: `৳${amount}`,
});

const packages = [
    { value: 'pro', label: 'Banij Pro', version: 'p1', discounted: false },
    { value: 'max', label: 'Banij Max', version: 'm1', discounted: true },
].map((one) => ({ ...one, note: null }));

const row: DiscountedPackage = {
    id: 'pro',
    name: 'Banij Pro',
    fee: money('50000.00'),
    status: 'scheduled',
    status_label: 'Scheduled',
    status_tone: 'info',
    is_live: true,
    registration: null,
    upgrade: {
        type: 'fixed',
        value: '4000.00',
        label: '৳4,000.00 off',
        price: null,
        percent_off: null,
    },
    starts_at: '2027-02-01T10:00',
    ends_at: '2027-02-10T10:00',
    starts_label: null,
    ends_label: null,
    version: 'p1',
};

const show = (editing: DiscountedPackage | null = null) =>
    render(
        <PackageDiscountForm
            editing={editing}
            packages={packages}
            open
            onClose={() => {}}
        />,
    );

const type = (name: string, value: string) => {
    const box = screen.getByTestId(name);

    fireEvent.change(
        box.matches('input, select')
            ? box
            : (box.querySelector('input, select') as Element),
        { target: { value } },
    );
};

const flip = (name: string) =>
    fireEvent.click(
        screen.getByTestId(name).querySelector('[role=switch]') as Element,
    );

const pick = (name: string, value: string) =>
    fireEvent.click(
        document.querySelector(
            `input[name="${name}"][value="${value}"]`,
        ) as Element,
    );

const save = () => {
    fireEvent.click(screen.getByTestId('coupon-submit'));

    return sent.mock.lastCall?.[0];
};

const asked = vi.fn();

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal(
        'fetch',
        vi.fn(async (_url: string, options: { body: string }) => {
            asked(JSON.parse(options.body));

            return {
                ok: true,
                json: async () => [
                    {
                        package: 'Banij Pro',
                        registration: {
                            regular: money('50,000.00'),
                            price: money('25,000.00'),
                            percent_off: 50,
                        },
                        upgrades: [
                            {
                                from: 'Banij Basic',
                                regular: money('900.00'),
                                price: null,
                                percent_off: 0,
                            },
                        ],
                    },
                ],
            };
        }),
    );
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
    sent.mockClear();
    asked.mockClear();
});

describe('a discount on packages', () => {
    it('sends one figure for new registrations and another for upgrades', () => {
        show();
        fireEvent.click(screen.getByText('Banij Pro'));
        type('discount-registration-value', '12.50');
        flip('discount-upgrade');
        type('discount-upgrade-type', 'fixed');
        type('discount-upgrade-value', '4000');

        expect(save()).toEqual({
            packages: ['pro'],
            registration: { on: true, type: 'percentage', value: '12.50' },
            upgrade: { on: true, type: 'fixed', value: '4000' },
            starts: 'now',
            starts_at: '',
            duration: 'open',
            ends_at: '',
            versions: { pro: 'p1' },
        });
    });

    it('shows what partners pay, as the server works it out', async () => {
        show();
        type('discount-registration-value', '50');
        await act(() => vi.advanceTimersByTimeAsync(300));
        // Nothing to ask before a package is chosen.
        expect(asked).not.toHaveBeenCalled();

        fireEvent.click(screen.getByText('Banij Pro'));
        await act(() => vi.advanceTimersByTimeAsync(300));

        expect(asked).toHaveBeenCalledExactlyOnceWith({
            packages: ['pro'],
            registration: { type: 'percentage', value: '50' },
            upgrade: null,
        });

        const pays = screen.getByTestId('partners-pay');
        expect(pays.textContent).toContain('৳25,000.00');
        expect(pays.querySelector('s')?.textContent).toBe('৳50,000.00');
        expect(pays.textContent).toContain('50% OFF');
        // A discount too big for a small step up is not used, and says so.
        expect(pays.textContent).toContain('Upgrade from Banij Basic');
        expect(pays.textContent).toContain('package.offer.not_used');
    });

    it('says when it takes the place of another discount', () => {
        show();
        fireEvent.click(screen.getByText('Banij Pro'));
        expect(screen.queryByTestId('discount-replaces')).toBeNull();

        fireEvent.click(screen.getByText('Banij Max'));
        expect(screen.getByTestId('discount-replaces').textContent).toBe(
            'Replaces the discount on Banij Max.',
        );
    });

    it('asks for a date only where one is needed', () => {
        show();

        expect(screen.queryByTestId('offer-starts-at')).toBeNull();
        expect(screen.queryByTestId('offer-ends-at')).toBeNull();

        pick('offer_starts', 'scheduled');
        pick('offer_duration', 'limited');

        expect(screen.getByTestId('offer-starts-at')).toBeTruthy();
        expect(screen.getByTestId('offer-ends-at')).toBeTruthy();
    });

    it('opens on the discount that is set', () => {
        show(row);

        expect(save()).toMatchObject({
            packages: ['pro'],
            registration: { on: false },
            upgrade: { on: true, type: 'fixed', value: '4000.00' },
            starts: 'scheduled',
            starts_at: '2027-02-01T10:00',
            duration: 'limited',
            ends_at: '2027-02-10T10:00',
        });
    });

    it('keeps the figures of one that is over, and not its dates', () => {
        show({ ...row, status: 'expired', is_live: false });

        expect(save()).toMatchObject({
            upgrade: { on: true, value: '4000.00' },
            starts: 'now',
            duration: 'open',
            ends_at: '',
        });
    });
});
