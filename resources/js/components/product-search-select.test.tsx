// @vitest-environment jsdom

import { act, cleanup, fireEvent, render } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ProductSearchSelect, { ProductThumb } from './product-search-select';
import type { ProductOption } from './product-search-select';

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

const shirt: ProductOption = {
    sku: 'BPC-100',
    label: 'Cotton shirt',
    price: { amount: '850.00', currency: 'BDT', formatted: '৳850.00' },
    image: 'https://cdn.example/shirt.webp',
    stock: 4,
};
const cap: ProductOption = {
    ...shirt,
    sku: 'BPC-200',
    label: 'Cap',
    image: null,
    stock: 0,
};

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal(
        'fetch',
        vi.fn(async () => ({ json: async () => ({ data: [shirt, cap] }) })),
    );
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    vi.unstubAllGlobals();
});

const openResults = async () => {
    fireEvent.focus(document.querySelector('[role="combobox"]')!);
    await act(async () => {
        await vi.advanceTimersByTimeAsync(250);
    });
};

describe('the product search', () => {
    it('lists each match with its photo, BPC, stock in words and price', async () => {
        render(
            <ProductSearchSelect
                value=""
                selectedLabel={null}
                onSelect={vi.fn()}
                onClear={vi.fn()}
                searchUrl={(term) => `/products?search=${term}`}
                ariaLabel="Product"
            />,
        );
        await openResults();

        const options = document.querySelectorAll('[role="option"]');
        expect(options).toHaveLength(2);
        expect(options[0].querySelector('img')?.getAttribute('src')).toBe(
            'https://cdn.example/shirt.webp',
        );
        expect(options[0].textContent).toContain('BPC-100');
        expect(options[0].textContent).toContain(
            'store_orders.create.in_stock {"count":4}',
        );
        expect(options[0].textContent).toContain('৳850.00');
        expect(options[1].querySelector('img')).toBeNull();
        expect(options[1].textContent).toContain(
            'store_orders.create.out_of_stock',
        );
    });

    it('hands the picked product to the page and clears the box', async () => {
        const onSelect = vi.fn();
        render(
            <ProductSearchSelect
                value=""
                selectedLabel={null}
                onSelect={onSelect}
                onClear={vi.fn()}
                searchUrl={(term) => `/products?search=${term}`}
                ariaLabel="Product"
            />,
        );
        await openResults();

        fireEvent.mouseDown(document.querySelectorAll('[role="option"]')[1]);

        expect(onSelect).toHaveBeenCalledWith(cap);
        expect(document.querySelector('[role="listbox"]')).toBeNull();
    });
});

describe('the product search while it waits', () => {
    const search = (term: string) => `/products?search=${term}`;
    const open = () =>
        render(
            <ProductSearchSelect
                value=""
                selectedLabel={null}
                onSelect={vi.fn()}
                onClear={vi.fn()}
                searchUrl={search}
                ariaLabel="Product"
            />,
        );
    const box = () => document.querySelector('[role="combobox"]')!;

    it('stands in the outline of its rows from the moment it opens', async () => {
        open();
        fireEvent.focus(box());

        expect(document.querySelector('[data-skeleton]')).not.toBeNull();
        expect(document.querySelector('img')).toBeNull();
        expect(document.body.textContent).not.toContain('no_results');

        await act(async () => {
            await vi.advanceTimersByTimeAsync(250);
        });
        expect(document.querySelector('[data-skeleton]')).toBeNull();
        expect(document.querySelectorAll('[role="option"]')).toHaveLength(2);
    });

    it('takes no answer to letters that have changed since', async () => {
        const answers: Record<string, (rows: ProductOption[]) => void> = {};
        vi.stubGlobal(
            'fetch',
            vi.fn(
                (url: string) =>
                    new Promise((resolve) => {
                        answers[url] = (data) =>
                            resolve({ json: async () => ({ data }) });
                    }),
            ),
        );
        open();
        await openResults();
        fireEvent.change(box(), { target: { value: 'cap' } });
        await act(async () => {
            await vi.advanceTimersByTimeAsync(250);
        });

        await act(async () => answers[search('cap')]([cap]));
        await act(async () => answers[search('')]([shirt, cap]));

        const options = document.querySelectorAll('[role="option"]');
        expect(options).toHaveLength(1);
        expect(options[0].textContent).toContain('Cap');
    });
});

describe('a product photo', () => {
    it('shows the no-photo mark when the photo cannot be fetched', () => {
        const { container } = render(
            <ProductThumb
                src="https://cdn.example.com/gone.jpg"
                label="Kettle"
            />,
        );

        fireEvent.error(container.querySelector('img')!);

        expect(container.querySelector('img')).toBeNull();
        expect(container.querySelector('svg')).not.toBeNull();
    });
});
