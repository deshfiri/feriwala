// @vitest-environment jsdom

import { render } from '@testing-library/react';
import { useRef } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    arrive,
    arriving,
    forgetHowRisesWent,
    partsThatArrive,
    useArrivalOfNext,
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
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    forgetHowRisesWent();
    document.documentElement.removeAttribute('data-lite');
    lessMotion = false;
    Element.prototype.animate = animate as never;
    window.matchMedia = ((query: string) => ({
        matches: lessMotion && query.includes('reduce'),
    })) as never;
    Object.assign(page, { component: 'orders/index', url: '/orders' });
});

afterEach(() => {
    animate.mockClear();
    vi.useRealTimers();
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

    it('comes up softly: a fade and a short rise, nothing else', () => {
        const { rerender } = render(<Page />);

        Object.assign(page, { component: 'wallet/index', url: '/wallet' });
        rerender(<Page />);

        expect(animate).toHaveBeenCalledTimes(2);

        const [frames] = animate.mock.calls[0] as [Keyframe[]];

        // Only what the browser draws by itself moves.
        expect(
            frames.every((frame) =>
                Object.keys(frame).every((key) =>
                    ['opacity', 'transform'].includes(key),
                ),
            ),
        ).toBe(true);
        // Never a blank: it can be read from the first frame.
        expect(Number(frames[0].opacity)).toBeGreaterThan(0);
        // And it ends where it always was.
        expect(frames.at(-1)).toEqual({ opacity: 1, transform: 'none' });
    });

    it('waits for the page to be drawn before it rises', () => {
        const pause = vi.fn();
        const play = vi.fn();
        animate.mockReturnValue({ pause, play });
        const frames: FrameRequestCallback[] = [];
        vi.spyOn(window, 'requestAnimationFrame').mockImplementation(
            (callback) => frames.push(callback),
        );

        const { rerender } = render(<Page />);
        Object.assign(page, { component: 'wallet/index', url: '/wallet' });
        rerender(<Page />);

        expect(pause).toHaveBeenCalledTimes(2);
        expect(play).not.toHaveBeenCalled();

        // The frame the new page is drawn in, then the one after it.
        frames.shift()?.(0);
        expect(play).not.toHaveBeenCalled();
        frames.shift()?.(16);
        expect(play).toHaveBeenCalledTimes(2);

        animate.mockReset();
        vi.restoreAllMocks();
    });

    it('holds a part put in again as the page settles, and raises it too', async () => {
        const pause = vi.fn();
        const play = vi.fn();
        animate.mockReturnValue({ pause, play, cancel: vi.fn() });
        const frames: FrameRequestCallback[] = [];
        vi.spyOn(window, 'requestAnimationFrame').mockImplementation(
            (callback) => frames.push(callback),
        );

        const { container, rerender } = render(<Page />);
        Object.assign(page, { component: 'wallet/index', url: '/wallet' });
        rerender(<Page />);

        // The page puts its list in again, as a page does just after it is drawn.
        const list = container.querySelector('section') as HTMLElement;
        const again = document.createElement('section');
        list.replaceWith(again);
        await Promise.resolve();

        const parts = animate.mock.contexts as Element[];
        expect(parts).toContain(again);

        frames.splice(0).forEach((callback) => callback(0));
        frames.splice(0).forEach((callback) => callback(16));
        // The header and the new list rise; the list taken out does not.
        expect(play).toHaveBeenCalledTimes(2);

        animate.mockReset();
        vi.restoreAllMocks();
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

describe('a device that cannot draw it smoothly', () => {
    /** A page opened while every frame is drawn by hand, at the times given. */
    function openPage() {
        const pause = vi.fn();
        const play = vi.fn();
        const cancel = vi.fn();
        animate.mockReturnValue({ pause, play, cancel });
        const frames: FrameRequestCallback[] = [];
        vi.spyOn(window, 'requestAnimationFrame').mockImplementation(
            (callback) => frames.push(callback),
        );

        const view = render(<Page />);
        const opened = performance.now();
        Object.assign(page, {
            component: `page/${Math.random()}`,
            url: `/p/${Math.random()}`,
        });
        view.rerender(<Page />);

        /** Draws the next frame `after` ms from when the page was opened. */
        const frameAt = (after: number) => frames.shift()?.(opened + after);

        return { pause, play, cancel, frameAt, view };
    }

    afterEach(() => {
        animate.mockReset();
        vi.restoreAllMocks();
    });

    it('shows a page at once that is not steady soon: it is never held back long', () => {
        const { play, cancel, frameAt } = openPage();

        // Each frame a twentieth of a second late.
        frameAt(60);
        frameAt(130);

        expect(play).not.toHaveBeenCalled();
        expect(cancel).toHaveBeenCalledTimes(2);
    });

    it('shows a page at once when the browser draws no frames at all', () => {
        const { play, cancel } = openPage();

        vi.advanceTimersByTime(200);

        expect(play).not.toHaveBeenCalled();
        expect(cancel).toHaveBeenCalledTimes(2);
    });

    it('shows the page at once when a frame stutters on the way up', () => {
        const { play, cancel, frameAt } = openPage();

        frameAt(10);
        frameAt(20);
        expect(play).toHaveBeenCalledTimes(2);
        expect(cancel).not.toHaveBeenCalled();

        frameAt(36);
        frameAt(120);
        expect(cancel).toHaveBeenCalledTimes(2);
    });

    it('rests after two stutters in a row, then tries once more', () => {
        const stutterOnce = () => {
            const { frameAt, view } = openPage();
            frameAt(60);
            frameAt(130);
            view.unmount();
        };

        stutterOnce();
        stutterOnce();
        animate.mockClear();

        for (let rest = 0; rest < 8; rest += 1) {
            arrive([document.createElement('div')]);
        }
        expect(animate).not.toHaveBeenCalled();

        arrive([document.createElement('div')]);
        expect(animate).toHaveBeenCalledTimes(1);
    });

    it('lets a page that was left before it rose be seen where it is', () => {
        const { play, cancel, view } = openPage();

        view.unmount();

        expect(play).not.toHaveBeenCalled();
        expect(cancel).toHaveBeenCalledTimes(2);
    });

    it('does not move on a device with the lite look', () => {
        document.documentElement.setAttribute('data-lite', '');

        const { rerender } = render(<Page />);
        Object.assign(page, { component: 'wallet/index', url: '/wallet' });
        rerender(<Page />);
        arrive([document.createElement('div')]);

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

describe('a card that stays while what is in it changes', () => {
    function Card({ shown }: { shown: string }) {
        const card = useRef<HTMLDivElement>(null);
        useArrivalOfNext(card, shown);

        return (
            <div ref={card}>
                <h1>{shown}</h1>
                <form />
            </div>
        );
    }

    it('brings up what is next, and nothing while it is the same', () => {
        const { rerender } = render(<Card shown="email" />);
        rerender(<Card shown="email" />);
        expect(animate).not.toHaveBeenCalled();

        rerender(<Card shown="mobile" />);
        expect(animate).toHaveBeenCalledTimes(2);
    });

    it('does not move for somebody who asked for less motion', () => {
        lessMotion = true;
        const { rerender } = render(<Card shown="email" />);
        rerender(<Card shown="mobile" />);

        expect(animate).not.toHaveBeenCalled();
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
