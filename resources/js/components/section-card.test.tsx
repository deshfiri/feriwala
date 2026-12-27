// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import SectionCard from './section-card';

describe('the titled panel', () => {
    it('never lets its buttons grow wider than the card: they go under each other', () => {
        render(
            <SectionCard
                title="Returns and exchanges"
                actions={
                    <>
                        <button type="button">Request a return</button>
                        <button type="button">Report a damaged item</button>
                    </>
                }
            >
                None yet.
            </SectionCard>,
        );

        expect(
            screen.getByRole('button', { name: 'Request a return' })
                .parentElement,
        ).toHaveClass('max-w-full', 'flex-wrap');
    });
});
