import { describe, expect, it } from 'vitest';
import data from '../../data/phone-rules.json';
import {
    formatNational,
    limitPhone,
    parsePhone,
    phoneCountry,
    phoneDigits,
    phoneExample,
    readCountry,
    readPhone,
} from './phone';

const countries = Object.entries(data.countries);

describe('every country', () => {
    it.each(countries)('%s takes its own number', (iso, rule) => {
        const full = `+${rule.code}${rule.example}`;

        expect(parsePhone(iso, rule.example)?.e164).toBe(full);
        expect(parsePhone(iso, full)?.e164).toBe(full);
        expect(parsePhone(iso, phoneExample(iso))?.e164).toBe(full);
        expect(limitPhone(iso, rule.example)).toBe(rule.example);
        expect(phoneDigits(formatNational(iso, rule.example))).toBe(
            rule.example,
        );
    });
});

describe('a number', () => {
    it('may have its zero, its code, or Bangla digits', () => {
        for (const typed of [
            '01712345678',
            '1712-345678',
            '8801712345678',
            '০১৭১২৩৪৫৬৭৮',
            '+880 1712 345678',
        ]) {
            expect(parsePhone('BD', typed)?.e164).toBe('+8801712345678');
        }
    });

    it('is refused when it is not a mobile of that country', () => {
        for (const typed of ['01212345678', '0171234567', '+447400123456']) {
            expect(parsePhone('BD', typed)).toBeNull();
        }
    });

    it('cannot be typed longer than it can be', () => {
        expect(limitPhone('BD', '017123456789999')).toBe('01712345678');
        expect(limitPhone('BD', '17123456789999')).toBe('1712345678');
    });

    it('knows its country when typed in full', () => {
        expect(phoneCountry('+447400123456', 'BD')).toBe('GB');
        expect(phoneCountry('+15062345678', 'BD')).toBe('CA');
        expect(phoneCountry('01712345678', 'BD')).toBeNull();
        expect(parsePhone('US', '5062345678')?.country).toBe('CA');
    });
});

describe('a saved number', () => {
    it('is shown with its code, and its country known', () => {
        expect(readPhone('+8801712345678')).toMatchObject({
            country: 'BD',
            shown: '+880 1712-345678',
        });
        expect(readPhone('01712345678')?.shown).toBe('+880 1712-345678');
        expect(readPhone('+971501234567')?.country).toBe('AE');
    });

    it('is left alone when it is hidden or not a whole number', () => {
        expect(readPhone('+880171****678')).toBeNull();
        expect(readPhone('12345')).toBeNull();
        expect(readPhone(null)).toBeNull();
    });
});

it('names a country by its code or its name', () => {
    expect(readCountry('BD')).toEqual({ code: 'BD', name: 'Bangladesh' });
    expect(readCountry('Bangladesh')?.code).toBe('BD');
    expect(readCountry('Atlantis')).toBeNull();
});
