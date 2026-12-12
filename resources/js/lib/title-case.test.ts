import { describe, expect, it } from 'vitest';
import { titleCase } from './title-case';

describe('menu titles', () => {
    it.each([
        ['Logo and colours', 'Logo and Colours'],
        ['domain and hosting', 'Domain and Hosting'],
        ['Email and SMS', 'Email and SMS'],
        ['Returns, Exchanges & Damages', 'Returns, Exchanges & Damages'],
        ['and the rest', 'And the Rest'],
        ['স্টোরফ্রন্ট আপডেট', 'স্টোরফ্রন্ট আপডেট'],
    ])('writes %s as %s', (text, expected) => {
        expect(titleCase(text)).toBe(expected);
    });
});
