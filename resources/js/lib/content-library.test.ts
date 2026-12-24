import { describe, expect, it } from 'vitest';
import { suggestType } from '@/hooks/use-content-uploads';
import { formatBytes, namesFor, reasonIn } from '@/lib/content-library';
import type { ContentTypes } from '@/types/content-library';

const t = (key: string) => key.split('.').pop() ?? key;

describe('what content is called before it is published', () => {
    it('goes on from the last number of each type, in the order of the list', () => {
        expect(
            namesFor(
                ['product_video', 'product_poster', 'product_video'],
                { product_video: 3 },
                t,
            ),
        ).toEqual([
            'product_video 04',
            'product_poster 01',
            'product_video 05',
        ]);
    });

    it('counts on past 99', () => {
        expect(namesFor(['ad_copy'], { ad_copy: 99 }, t)).toEqual([
            'ad_copy 100',
        ]);
    });
});

describe('what a file is for', () => {
    const types: ContentTypes = {
        video: ['product_video', 'promotional_video', 'other'],
        image: ['product_image', 'product_poster', 'other'],
        document: ['document', 'other'],
        text: ['ad_copy'],
        link: ['external_link'],
        image_link: ['product_image', 'product_poster'],
    };

    it('is a product image unless its own name says poster', () => {
        expect(suggestType('image', 'DSC_001.png', types)).toBe(
            'product_image',
        );
        expect(suggestType('image', 'Eid Poster 2.png', types)).toBe(
            'product_poster',
        );
        expect(suggestType('video', 'clip.mov', types)).toBe('product_video');
        expect(suggestType('document', 'manual.pdf', types)).toBe('document');
    });
});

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
