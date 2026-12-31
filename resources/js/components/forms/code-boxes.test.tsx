// @vitest-environment jsdom

import { act, fireEvent, render } from '@testing-library/react';
import { useState } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import CodeBoxes from './code-boxes';

const boxes = () => document.querySelector<HTMLInputElement>('input')!;

function Asked({ checking }: { checking: boolean }) {
    const [code, setCode] = useState('');

    return (
        <>
            <CodeBoxes
                length={6}
                value={code}
                onChange={setCode}
                checking={checking}
            />
            <button type="button">elsewhere</button>
        </>
    );
}

beforeEach(() => {
    document.elementFromPoint = () => null;
});

describe('the boxes a code is typed in', () => {
    it('takes digits only, and keeps them until the code has been checked', async () => {
        const page = render(<Asked checking={false} />);

        await act(async () => {
            fireEvent.change(boxes(), { target: { value: '12a' } });
        });
        expect(boxes().value).toBe('');

        await act(async () => {
            fireEvent.change(boxes(), { target: { value: '123456' } });
        });
        await act(async () => page.rerender(<Asked checking />));
        expect(boxes().value).toBe('123456');
        expect(boxes()).toBeDisabled();
    });

    it('is empty again after a refused code, with the cursor in the first box', async () => {
        const page = render(<Asked checking={false} />);

        await act(async () => {
            fireEvent.change(boxes(), { target: { value: '123456' } });
        });
        document.querySelector('button')!.focus();
        await act(async () => page.rerender(<Asked checking />));
        await act(async () => page.rerender(<Asked checking={false} />));

        expect(boxes().value).toBe('');
        expect(document.activeElement).toBe(boxes());
    });
});
