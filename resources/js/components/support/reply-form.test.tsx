// @vitest-environment jsdom

import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import ReplyForm from './reply-form';

vi.mock('@inertiajs/react', async () => {
    const { createElement } = await import('react');

    return {
        Link: ({ children }: { children?: unknown }) =>
            createElement('a', {}, children as never),
        Form: ({
            children,
        }: {
            children: (state: {
                errors: Record<string, string>;
                processing: boolean;
            }) => unknown;
        }) =>
            createElement(
                'form',
                {},
                children({ errors: {}, processing: false }) as never,
            ),
    };
});

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({ t: (key: string) => key }),
}));

function setup(maxFiles = 2) {
    render(
        <ReplyForm
            form={{ action: '/support/1/replies', method: 'post' }}
            limits={{ max_files: maxFiles, accept: '.png,.pdf' }}
            placeholder="Write a reply"
            submitLabel="Send"
        />,
    );

    return document.getElementById('support-reply-files') as HTMLInputElement;
}

const file = (name: string) =>
    new File(['x'.repeat(2048)], name, { type: 'image/png' });

describe('the support reply box', () => {
    it('shows each chosen file as a chip that can be taken off again', () => {
        const input = setup();

        fireEvent.change(input, { target: { files: [file('one.png')] } });
        expect(screen.getByText('one.png')).toBeInTheDocument();
        expect(screen.getByText('2 KB')).toBeInTheDocument();

        fireEvent.click(
            screen.getByRole('button', { name: 'support.files.remove' }),
        );
        expect(screen.queryByText('one.png')).toBeNull();
    });

    it('takes files dropped on the box, up to the limit, and says when there were too many', () => {
        setup(1);

        fireEvent.drop(
            document.querySelector(
                '[data-test="support-reply-box"]',
            ) as HTMLElement,
            { dataTransfer: { files: [file('a.png'), file('b.png')] } },
        );

        expect(screen.getByText('a.png')).toBeInTheDocument();
        expect(screen.queryByText('b.png')).toBeNull();
        expect(screen.getByText('support.files.too_many')).toBeInTheDocument();
    });

    it('sends on Ctrl + Enter', () => {
        setup();
        const form = document.querySelector('form') as HTMLFormElement;
        const requestSubmit = vi.fn();
        form.requestSubmit = requestSubmit;

        fireEvent.keyDown(screen.getByPlaceholderText('Write a reply'), {
            key: 'Enter',
            ctrlKey: true,
        });

        expect(requestSubmit).toHaveBeenCalled();
    });
});
