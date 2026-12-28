// @vitest-environment jsdom

import { cleanup, render } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import Traced from './traced';

const conversation = (classes: string) => ({
    heads: [`div class="${classes}" data-opens-at-end=""`],
    pieces: [[0, '4 2 3']] as [number, string][],
});

describe('a skeleton drawn from a trace', () => {
    beforeEach(() => {
        document.head.innerHTML =
            '<style>.scrolls { overflow-y: auto }</style>';
        vi.spyOn(Element.prototype, 'scrollHeight', 'get').mockReturnValue(900);
    });
    afterEach(() => {
        cleanup();
        document.head.innerHTML = '';
        vi.restoreAllMocks();
    });

    it('starts a conversation at its newest message, as the page does', () => {
        const { container } = render(
            <Traced trace={conversation('scrolls')} />,
        );

        expect(container.querySelector('.scrolls')?.scrollTop).toBe(900);
        expect(container.firstElementChild?.scrollTop).toBe(0);
    });

    it('and where the whole page scrolls, as on a phone, the page', () => {
        const { container } = render(<Traced trace={conversation('')} />);

        expect(container.firstElementChild?.scrollTop).toBe(900);
    });
});
