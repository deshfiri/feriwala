// @vitest-environment jsdom

import { render, screen, waitFor } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { TooltipProvider } from '@/components/ui/tooltip';
import DescriptionEditor, { normaliseLink } from './description-editor';

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

describe('normaliseLink', () => {
    it('keeps the schemes the server keeps and adds https to a bare address', () => {
        expect(normaliseLink('https://example.com/a')).toBe(
            'https://example.com/a',
        );
        expect(normaliseLink('mailto:shop@example.com')).toBe(
            'mailto:shop@example.com',
        );
        expect(normaliseLink('tel:+8801711111111')).toBe('tel:+8801711111111');
        expect(normaliseLink(' example.com ')).toBe('https://example.com');
    });

    it('refuses any other scheme rather than storing it', () => {
        expect(normaliseLink('javascript:alert(1)')).toBeNull();
        expect(normaliseLink('data:text/html,x')).toBeNull();
        expect(normaliseLink('   ')).toBeNull();
    });
});

describe('DescriptionEditor', () => {
    it('submits what it was given and offers the whole toolbar', async () => {
        const { container } = render(
            <TooltipProvider>
                <DescriptionEditor
                    name="description"
                    label="Full description"
                    defaultValue="<h2>Specs</h2><p>Light</p>"
                />
            </TooltipProvider>,
        );

        const field = container.querySelector<HTMLInputElement>(
            'input[type="hidden"][name="description"]',
        );

        expect(field?.value).toBe('<h2>Specs</h2><p>Light</p>');

        await waitFor(() => expect(screen.getByRole('toolbar')).toBeTruthy());

        for (const label of [
            'editor.bold',
            'editor.bullet_list',
            'editor.align_center',
            'editor.link',
            'editor.table',
            'editor.undo',
        ]) {
            expect(screen.getByRole('button', { name: label })).toBeTruthy();
        }

        expect(
            screen.getByRole('textbox', { name: 'Full description' }),
        ).toBeTruthy();
    });
});
