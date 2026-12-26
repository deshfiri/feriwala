// @vitest-environment jsdom

import { cleanup, fireEvent, render } from '@testing-library/react';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import NativeSelect from './native-select';

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

afterEach(() => cleanup());

/**
 * A form drawn again on every `input`, as the Edit details pop-up measured
 * its changes: the case where a picked choice used to fall back (2026-12-27).
 */
function Watched({ onPick }: { onPick?: (value: string) => void }) {
    const [value, setValue] = useState('');
    const [, setTyped] = useState(0);

    return (
        <form onInput={() => setTyped((count) => count + 1)}>
            <NativeSelect
                value={value}
                onChange={(event) => {
                    setValue(event.target.value);
                    onPick?.(event.target.value);
                }}
            >
                <option value="">Choose…</option>
                <option value="a">A</option>
                <option value="b">B</option>
            </NativeSelect>
        </form>
    );
}

const select = () => document.querySelector('select') as HTMLSelectElement;

/** What a browser does when a choice is clicked: the value, `input`, then `change`. */
const pick = (value: string) => {
    select().value = value;
    fireEvent.input(select());
    fireEvent.change(select());
};

describe('the native select', () => {
    it('takes a choice on input, before anything can draw the form again', () => {
        // In Chrome a form redrawn between `input` and `change` put a
        // controlled select back (2026-12-27); the choice must land first.
        const onPick = vi.fn();
        render(<Watched onPick={onPick} />);

        select().value = 'b';
        fireEvent.input(select());

        expect(onPick).toHaveBeenCalledWith('b');
        expect(select().value).toBe('b');
    });

    it('tells the screen once per choice', () => {
        const onPick = vi.fn();
        render(<Watched onPick={onPick} />);

        pick('a');
        pick('b');

        expect(onPick.mock.calls).toEqual([['a'], ['b']]);
    });

    it('still tells a change that comes without input', () => {
        const onPick = vi.fn();
        render(<Watched onPick={onPick} />);

        select().value = 'a';
        fireEvent.change(select());

        expect(onPick).toHaveBeenCalledWith('a');
        expect(select().value).toBe('a');
    });

    it('leaves an uncontrolled select to post as it is', () => {
        render(
            <form>
                <NativeSelect name="gender" defaultValue="">
                    <option value="">—</option>
                    <option value="female">Female</option>
                </NativeSelect>
            </form>,
        );

        pick('female');

        expect(
            new FormData(document.querySelector('form')!).get('gender'),
        ).toBe('female');
    });
});
