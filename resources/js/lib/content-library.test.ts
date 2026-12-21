import { describe, expect, it } from 'vitest';
import { formatBytes, reasonIn } from '@/lib/content-library';

describe('formatBytes', () => {
    it('says a size as people do', () => {
        expect(formatBytes(6)).toBe('6 B');
        expect(formatBytes(820 * 1024)).toBe('820 KB');
        expect(formatBytes(1.2 * 1024 * 1024)).toBe('1.2 MB');
        expect(formatBytes(1024 ** 3)).toBe('1 GB');
    });
});

it('says a field’s own reason before the general one', () => {
    expect(
        reasonIn({ message: 'Invalid.', errors: { file: ['Too large.'] } }),
    ).toBe('Too large.');
    expect(reasonIn({ message: '' })).toBeNull();
    expect(reasonIn(null)).toBeNull();
});
