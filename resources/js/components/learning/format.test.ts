import { describe, expect, it } from 'vitest';
import { formatDuration, timeAgo } from './format';

describe('learning formats', () => {
    it('writes a length as m:ss, or h:mm:ss past an hour', () => {
        expect(formatDuration(245)).toBe('4:05');
        expect(formatDuration(3930)).toBe('1:05:30');
        expect(formatDuration(0)).toBeNull();
        expect(formatDuration(null)).toBeNull();
    });

    it('says how long ago something was published', () => {
        const now = Date.parse('2026-12-14T12:00:00Z');

        expect(timeAgo('2026-12-11T12:00:00Z', 'en', now)).toBe('3 days ago');
        expect(timeAgo(null, 'en', now)).toBe('');
    });
});
