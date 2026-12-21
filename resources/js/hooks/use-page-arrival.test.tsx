// @vitest-environment jsdom

import { render } from '@testing-library/react';
import { useRef } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    arrive,
    arriving,
    partsThatArrive,
    usePageArrival,
    useSectionArrival,
} from '@/hooks/use-page-arrival';

const { page } = vi.hoisted(() => ({
    page: { component: 'orders/index', url: '/orders' },
}));

vi.mock('@inertiajs/react', () => ({ usePage: () => page }));

const animate = vi.fn();
let lessMotion = false;

beforeEach(() => {
    lessMotion = false;
    Element.prototype.animate = animate as never;
    window.matchMedia = ((query: string) => ({
        matches: lessMotion && query.includes('reduce'),
    })) as never;
    Object.assign(page, { component: 'orders/index', url: '/orders' });
});

afterEach(() => {
    animate.mockClear();
});

function Page() {
    const content = useRef<HTMLDivElement>(null);

    usePageArrival(content);

    return (
        <div ref={content}>
            <header>Title</header>
            <section>List</section>
        </div>
    );
}

describe('a page that was opened', () => {
    it('is simply there when Banij starts: nothing arrives', () => {
        render(<Page />);

        expect(animate).not.toHaveBeenCalled();
    });

    it('comes up softly, by its opacity alone', () => {
        const { rerender } = render(<Page />);

        Object.assign(page, { component: 'wallet/index', url: '/wallet' });
        rerender(<Page />);

        expect(animate).toHaveBeenCalledTimes(2);

        const [frames] = animate.mock.calls[0] as [Keyframe[]];

        expect(
            frames.every((frame) => Object.keys(frame).join() === 'opacity'),
        ).toBe(true);
        // Never a blank: it can be read from the first frame.
        expect(Number(frames[0].opacity)).toBeGreaterThan(0);
        expect(frames.at(-1)?.opacity).toBe(1);
    });

    it('is the same page still after a filter, a page turn or a refresh', () => {
        const { rerender } = render(<Page />);

        page.url = '/orders?status=paid&page=2';
        rerender(<Page />);
        page.url = '/orders#top';
        rerender(<Page />);

        expect(animate).not.toHaveBeenCalled();
    });

    it('does not move for somebody who asked for less motion', () => {
        lessMotion = true;

        const { rerender } = render(<Page />);

        Object.assign(page, { component: 'wallet/index', url: '/wallet' });
        rerender(<Page />);

        expect(animate).not.toHaveBeenCalled();
    });
});

describe('what arrives of a page', () => {
    const pageOf = (html: string) => {
        const root = document.createElement('div');

        root.innerHTML = html;

        return root;
    };

    it('is every part of it', () => {
        expect(partsThatArrive(pageOf('<p></p><p></p>'))).toHaveLength(2);
    });

    it('leaves out a menu that stays, and takes what is beside it', () => {
        const parts = partsThatArrive(
            pageOf(
                '<div id="settings"><nav data-stays="settings-menu"></nav><main></main></div><footer></footer>',
            ),
        );

        expect(parts.map((part) => part.tagName)).toEqual(['MAIN', 'FOOTER']);
    });
});

describe('a section that comes after its page', () => {
    function Section({ waiting }: { waiting: boolean }) {
        const section = useRef<HTMLDivElement>(null);

        useSectionArrival(section, waiting);

        return <div ref={section} />;
    }

    it('comes up softly once, in the place of its skeleton', () => {
        const { rerender } = render(<Section waiting />);

        expect(animate).not.toHaveBeenCalled();

        rerender(<Section waiting={false} />);
        rerender(<Section waiting={false} />);

        expect(animate).toHaveBeenCalledTimes(1);
    });

    it('is simply there when it came with its page', () => {
        render(<Section waiting={false} />);

        expect(animate).not.toHaveBeenCalled();
    });

    it('brings up a part that is put there later, once', () => {
        const page = (added: boolean) => (
            <div>{added && <p ref={arriving} />}</div>
        );
        const { rerender } = render(page(false));
        expect(animate).not.toHaveBeenCalled();

        rerender(page(true));
        rerender(page(true));
        expect(animate).toHaveBeenCalledTimes(1);
    });

    it('ignores a part that is not there', () => {
        expect(() => arrive([null])).not.toThrow();
    });
});
