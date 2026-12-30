// @vitest-environment jsdom

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import FormField from './form-field';

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

describe('a form field', () => {
    it('keeps its line of help under the box, so the box is level with the one beside it', () => {
        render(
            <FormField label="Priority" description="Higher shows first.">
                {(field) => <input {...field} />}
            </FormField>,
        );

        const box = screen.getByRole('textbox', { name: 'Priority' });
        const help = screen.getByText('Higher shows first.');

        expect(
            box.compareDocumentPosition(help) &
                Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
        expect(box).toHaveAccessibleDescription('Higher shows first.');
    });
});
