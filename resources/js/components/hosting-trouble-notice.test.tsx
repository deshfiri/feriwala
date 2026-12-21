// @vitest-environment jsdom

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import HostingTroubleNotice from './hosting-trouble-notice';

const toasts = vi.hoisted(() => ({ success: vi.fn(), error: vi.fn() }));

vi.mock('sonner', () => ({ toast: toasts }));
vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { translations: {} } }),
}));

const trouble = {
    since: '2026-12-18T10:00:00+06:00',
    silent: true,
    message: 'Hello, our shop shop.test is on your hosting.',
};

function clipboard(answer: () => Promise<void>) {
    const writeText = vi.fn((_text: string) => answer());
    Object.defineProperty(navigator, 'clipboard', {
        configurable: true,
        value: { writeText },
    });

    return writeText;
}

function openAndCopy() {
    fireEvent.click(
        screen.getByRole('button', { name: 'website.connection.hosting.open' }),
    );
    expect(screen.getByText(trouble.message)).toBeInTheDocument();
    fireEvent.click(
        screen.getByRole('button', { name: 'website.connection.hosting.copy' }),
    );
}

afterEach(() => vi.clearAllMocks());

describe('the hosting notice', () => {
    it('says which way is closed, and copies the message word for word', async () => {
        const writeText = clipboard(() => Promise.resolve());
        const { rerender } = render(<HostingTroubleNotice trouble={trouble} />);

        expect(
            screen.getByText('website.connection.hosting.both'),
        ).toBeInTheDocument();

        openAndCopy();
        await waitFor(() => expect(toasts.success).toHaveBeenCalledOnce());
        expect(writeText).toHaveBeenCalledWith(trouble.message);

        rerender(
            <HostingTroubleNotice trouble={{ ...trouble, silent: false }} />,
        );
        expect(
            screen.getByText('website.connection.hosting.one_way'),
        ).toBeInTheDocument();
    });

    it('says so when the browser will not copy, and leaves the message to select', async () => {
        vi.spyOn(console, 'warn').mockImplementation(() => undefined);
        clipboard(() => Promise.reject(new Error('denied')));
        render(<HostingTroubleNotice trouble={trouble} />);

        openAndCopy();
        await waitFor(() => expect(toasts.error).toHaveBeenCalledOnce());
        expect(toasts.success).not.toHaveBeenCalled();
        expect(screen.getByText(trouble.message)).toBeInTheDocument();
    });
});
