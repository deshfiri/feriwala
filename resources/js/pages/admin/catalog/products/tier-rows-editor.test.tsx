// @vitest-environment jsdom

import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import TierRowsEditor, { filledTierRows, tierRow } from './tier-rows-editor';
import type { TierRow } from './tier-rows-editor';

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

afterEach(() => cleanup());

function Harness({
    initial,
    errors = {},
    notApplying,
}: {
    initial: TierRow[];
    errors?: Record<string, string>;
    notApplying?: number[];
}) {
    const [rows, setRows] = useState(initial);

    return (
        <TierRowsEditor
            rows={rows}
            onChange={setRows}
            errors={errors}
            notApplying={notApplying}
        />
    );
}

const byTest = (id: string) =>
    Array.from(document.querySelectorAll(`[data-test="${id}"]`));

const covers = () =>
    byTest('tier-covers').map((element) => element.textContent);

describe('the quantity pricing table', () => {
    it('says the base price applies everywhere while there are no tiers', () => {
        render(<Harness initial={[]} />);

        expect(screen.getByText('catalog.tiers.empty')).toBeTruthy();
        expect(byTest('tier-below')).toHaveLength(0);
    });

    it('shows which order sizes each band covers, whatever order they were typed in', () => {
        render(
            <Harness
                initial={[
                    tierRow('50', '2100'),
                    tierRow('10', '2300'),
                    tierRow('11', '2250'),
                ]}
            />,
        );

        expect(covers()).toEqual([
            'catalog.tiers.covers_open {"from":50}',
            'catalog.tiers.covers_one {"from":10}',
            'catalog.tiers.covers {"from":11,"to":49}',
        ]);
        expect(byTest('tier-below')[0]?.textContent).toBe(
            'catalog.tiers.below {"quantity":10}',
        );
    });

    it('warns at once about a band below two units or a starting quantity used twice', () => {
        render(
            <Harness
                initial={[
                    tierRow('1', '100'),
                    tierRow('10', '90'),
                    tierRow('10', '80'),
                ]}
            />,
        );

        expect(screen.getByText('catalog.tiers.at_least_two')).toBeTruthy();
        expect(screen.getAllByText('catalog.tiers.repeated')).toHaveLength(2);
    });

    it('puts the server’s error on the row it names, over its own hint', () => {
        render(
            <Harness
                initial={[tierRow('1', '')]}
                errors={{
                    tiers: 'From 10 units costs more than the band before it.',
                    'tiers.0.min_quantity': 'Too low.',
                }}
            />,
        );

        expect(document.body.textContent).toContain(
            'From 10 units costs more than the band before it.',
        );
        expect(screen.getByText('Too low.')).toBeTruthy();
        expect(screen.queryByText('catalog.tiers.at_least_two')).toBeNull();
    });

    it('adds a row ready to type into, and removes one', () => {
        render(<Harness initial={[tierRow('10', '2300')]} />);

        fireEvent.click(screen.getByText('catalog.tiers.add'));

        const rows = byTest('tier-row');
        expect(rows).toHaveLength(2);
        expect(document.activeElement).toBe(rows[1].querySelector('input'));

        fireEvent.click(screen.getAllByLabelText('catalog.tiers.remove')[0]);
        expect(byTest('tier-row')).toHaveLength(1);
    });

    it('marks a saved band the server no longer charges', () => {
        render(
            <Harness
                initial={[tierRow('10', '2300'), tierRow('50', '2600')]}
                notApplying={[50]}
            />,
        );

        expect(
            screen.getAllByText('catalog.tiers.no_longer_applies'),
        ).toHaveLength(1);
    });

    it('sends the prices exactly as typed and leaves out rows left blank', () => {
        expect(
            filledTierRows([
                tierRow('10', '2300.50'),
                tierRow('', ''),
                tierRow('50', ''),
            ]),
        ).toEqual([
            { min_quantity: '10', unit_price: '2300.50' },
            { min_quantity: '50', unit_price: '' },
        ]);
    });
});
