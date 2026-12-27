// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import ChoiceGroup from './choice-group';

const choices = [
    { value: 'partner', label: 'Partner' },
    { value: 'banij', label: 'Banij' },
];

describe('a choice between cards', () => {
    it('chooses the card pressed, by a real radio under it', () => {
        const onChange = vi.fn();

        render(
            <ChoiceGroup
                name="payer"
                label="Who pays the charges"
                choices={choices}
                value="partner"
                onChange={onChange}
            />,
        );

        expect(screen.getByRole('radio', { name: 'Partner' })).toBeChecked();

        fireEvent.click(screen.getByText('Banij'));

        expect(onChange).toHaveBeenCalledWith('banij');
    });

    it('holds each hidden radio inside its own card', () => {
        render(
            <ChoiceGroup
                name="payer"
                label="Who pays the charges"
                choices={choices}
                value=""
                onChange={() => {}}
            />,
        );

        // Loose, a radio far down a form stretched the dialog round it, which
        // could then be scrolled on to an empty strip under its buttons.
        for (const radio of screen.getAllByRole('radio')) {
            expect(radio).toHaveClass('sr-only');
            expect(radio.closest('label')).toHaveClass('relative');
        }
    });
});
