// @vitest-environment jsdom
import { renderHook } from '@testing-library/react';
import { toast } from 'sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { repeatErrorToasts, useErrorToast } from './use-error-toast';

vi.mock('sonner', () => ({ toast: { error: vi.fn() } }));

describe('error notifications', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.mocked(toast.error).mockClear();
    });

    afterEach(() => vi.useRealTimers());

    it('says a refusal again when the same mistake is made again', () => {
        const refused = { email: 'These details do not match.' };

        // The first answer: the field's message is new, and shows itself.
        renderHook(() => useErrorToast(refused.email));
        repeatErrorToasts(refused);
        expect(toast.error).toHaveBeenCalledTimes(1);

        // The second: the field still holds the same words.
        vi.advanceTimersByTime(5000);
        repeatErrorToasts(refused);
        expect(toast.error).toHaveBeenCalledTimes(2);
        expect(toast.error).toHaveBeenLastCalledWith(refused.email);
    });

    it('leaves a message no field has shown to whoever asked for it', () => {
        repeatErrorToasts({ hidden: 'Never shown on this page.' });

        expect(toast.error).not.toHaveBeenCalled();
    });
});
