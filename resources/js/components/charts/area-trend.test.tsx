// @vitest-environment jsdom

import { cleanup, render } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';

vi.mock('@/hooks/use-measured-width', () => ({
    useMeasuredWidth: () => ({ ref: { current: null }, width: 700 }),
}));

const { default: AreaTrend } = await import('./area-trend');

afterEach(() => cleanup());

const MONTHS = [
    'Jan',
    'Feb',
    'Mar',
    'Apr',
    'May',
    'Jun',
    'Jul',
    'Aug',
    'Sep',
    'Oct',
    'Nov',
    'Dec',
];

it('always writes the last date, and leaves out one that would run into it', () => {
    const { container } = render(
        <AreaTrend
            emptyMessage="Nothing yet"
            series={[
                {
                    key: 'sales',
                    label: 'Sales',
                    points: MONTHS.map((label, index) => ({
                        label,
                        value: index + 1,
                        formatted: String(index + 1),
                    })),
                },
            ]}
        />,
    );

    const written = [...container.querySelectorAll('text')].map(
        (text) => text.textContent,
    );

    // Every other month fits at this width; November would sit on December.
    expect(written).toEqual(
        expect.arrayContaining(['Jan', 'Mar', 'Sep', 'Dec']),
    );
    expect(written).not.toContain('Nov');
    expect(written).not.toContain('Feb');
});
