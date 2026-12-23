// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

const { default: CorrectionLine } = await import('./correction-line');

describe('a field Banij asked to fix (D117)', () => {
    it('says nothing when nothing was asked', () => {
        const { container } = render(<CorrectionLine note={undefined} />);

        expect(container).toBeEmptyDOMElement();
    });

    it('says so, with the note when there is one', () => {
        render(
            <CorrectionLine note="No house number" label="Business address" />,
        );

        expect(screen.getByText('Business address:')).toBeVisible();
        expect(
            screen.getByText('onboarding.correction.fix_this_note'),
        ).toBeVisible();
    });

    it('says so without a note', () => {
        render(<CorrectionLine note="" />);

        expect(
            screen.getByText('onboarding.correction.fix_this'),
        ).toBeVisible();
    });
});
