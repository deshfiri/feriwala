import { describe, expect, it } from 'vitest';
import { matchesSearch } from './search';

describe('matchesSearch', () => {
    const karim = [
        'Karim Uddin',
        'karim@example.com',
        'ORD-260126-ABCD',
        '+8801712345678',
    ];

    it('finds what is there however it was typed', () => {
        expect(matchesSearch('karim', ...karim)).toBe(true);
        expect(matchesSearch('UDDIN karim', ...karim)).toBe(true);
        expect(matchesSearch('ord260126abcd', ...karim)).toBe(true);
        expect(matchesSearch('260126 abcd', ...karim)).toBe(true);
        expect(matchesSearch('০১৭১২-৩৪৫৬৭৮', ...karim)).toBe(true);
        expect(matchesSearch('+880 1712 345678', ...karim)).toBe(true);
        expect(matchesSearch('karim 01712', ...karim)).toBe(true);
        expect(matchesSearch('', ...karim)).toBe(true);
    });

    it('finds nothing that is not there', () => {
        expect(matchesSearch('salma', ...karim)).toBe(false);
        expect(matchesSearch('karim 01898', ...karim)).toBe(false);
    });
});
