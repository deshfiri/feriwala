// @vitest-environment jsdom
import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { usePriceRange } from '@/hooks/use-price-range';

beforeEach(() => {
    vi.useFakeTimers();
});
afterEach(() => {
    vi.useRealTimers();
});

const wait = (ms: number) =>
    act(() => {
        vi.advanceTimersByTime(ms);
    });

it('applies a typed price after a pause, without the box being left', () => {
    const setFilters = vi.fn();
    const { result } = renderHook(() =>
        usePriceRange({ price_min: null, price_max: '900' }, setFilters),
    );

    wait(1000);
    expect(setFilters).not.toHaveBeenCalled();

    act(() => result.current.setMin('5'));
    wait(300);
    act(() => result.current.setMin('500 '));
    wait(300);
    expect(setFilters).not.toHaveBeenCalled();

    wait(300);
    expect(setFilters).toHaveBeenCalledExactlyOnceWith({
        price_min: '500',
        price_max: '900',
    });
});

it('applies at once when asked, and only once', () => {
    const setFilters = vi.fn();
    const { result } = renderHook(() =>
        usePriceRange({ price_min: '100', price_max: null }, setFilters),
    );

    act(() => result.current.setMin(''));
    act(() => result.current.apply());
    wait(1000);

    expect(setFilters).toHaveBeenCalledExactlyOnceWith({
        price_min: undefined,
        price_max: undefined,
    });
});
