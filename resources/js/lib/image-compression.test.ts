import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    compressFormData,
    compressImage,
    IMAGE_MAX_DIMENSION,
    IMAGE_TARGET_BYTES,
} from './image-compression';

const MB = 1024 * 1024;

function photo(name: string, type: string, bytes: number): File {
    return new File([new Uint8Array(bytes)], name, { type });
}

/**
 * The browser's drawing is not available in tests, so the encoder is a stand-in
 * whose output shrinks with the picture and the quality the way a real one
 * does: roughly 0.6 of a byte per pixel at full quality.
 */
function fakeEncoder(outputType?: string) {
    const calls: { width: number; height: number; quality?: number }[] = [];

    const encode = (
        _bitmap: ImageBitmap,
        width: number,
        height: number,
        type: string,
        quality: number | undefined,
    ) => {
        calls.push({ width, height, quality });
        const bytes = Math.round(width * height * 0.6 * (quality ?? 1));

        return Promise.resolve(
            new Blob([new Uint8Array(bytes)], { type: outputType ?? type }),
        );
    };

    return { encode, calls };
}

beforeEach(() => {
    vi.stubGlobal(
        'createImageBitmap',
        vi.fn(() =>
            Promise.resolve({ width: 4000, height: 3000, close: vi.fn() }),
        ),
    );
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('compressing a photo before it is uploaded', () => {
    it('sends a large phone photo under 2 MB, still a JPEG, under its own name, never wider than 2560 pixels', async () => {
        const { encode, calls } = fakeEncoder();

        const result = await compressImage(
            photo('camera.jpg', 'image/jpeg', 9 * MB),
            encode,
        );

        expect(result.size).toBeLessThanOrEqual(IMAGE_TARGET_BYTES);
        expect(result.type).toBe('image/jpeg');
        expect(result.name).toBe('camera.jpg');
        expect(
            Math.max(...calls.map((call) => Math.max(call.width, call.height))),
        ).toBeLessThanOrEqual(IMAGE_MAX_DIMENSION);
        // Turned the right way up, from the photo's own note.
        expect(createImageBitmap).toHaveBeenCalledWith(expect.any(File), {
            imageOrientation: 'from-image',
        });
    });

    it('tries a lower quality before it makes the photo smaller', async () => {
        const { encode, calls } = fakeEncoder();

        await compressImage(photo('camera.jpg', 'image/jpeg', 9 * MB), encode);

        expect(calls[0]).toEqual({ width: 2560, height: 1920, quality: 0.85 });
        expect(calls[1].width).toBe(2560);
        expect(calls[1].quality).toBeLessThan(0.85);
    });

    it('keeps a PNG a PNG, making it smaller rather than lowering a quality it does not have', async () => {
        const { encode, calls } = fakeEncoder();

        const result = await compressImage(
            photo('logo.png', 'image/png', 6 * MB),
            encode,
        );

        expect(result.type).toBe('image/png');
        expect(result.size).toBeLessThanOrEqual(IMAGE_TARGET_BYTES);
        expect(calls.every((call) => call.quality === undefined)).toBe(true);
        expect(calls.length).toBeGreaterThan(1);
    });

    it('sends a photo already under 2 MB, and anything that is not a photo, exactly as picked', async () => {
        const { encode, calls } = fakeEncoder();
        const small = photo('small.jpg', 'image/jpeg', IMAGE_TARGET_BYTES);
        const pdf = photo('scan.pdf', 'application/pdf', 8 * MB);

        expect(await compressImage(small, encode)).toBe(small);
        expect(await compressImage(pdf, encode)).toBe(pdf);
        expect(calls).toHaveLength(0);
    });

    it('sends the original when the browser cannot read the photo, or would change its format', async () => {
        const big = photo('camera.webp', 'image/webp', 9 * MB);

        expect(await compressImage(big, fakeEncoder('image/png').encode)).toBe(
            big,
        );

        // Asked both ways, and it cannot open it either way.
        vi.mocked(createImageBitmap)
            .mockRejectedValueOnce(new Error('cannot decode'))
            .mockRejectedValueOnce(new Error('cannot decode'));
        expect(await compressImage(big, fakeEncoder().encode)).toBe(big);
    });

    it('asks again plainly when the browser will not open the photo turned upright', async () => {
        vi.mocked(createImageBitmap).mockRejectedValueOnce(
            new TypeError('imageOrientation is not supported'),
        );

        const result = await compressImage(
            photo('camera.jpg', 'image/jpeg', 9 * MB),
            fakeEncoder().encode,
        );

        expect(result.size).toBeLessThanOrEqual(IMAGE_TARGET_BYTES);
        expect(createImageBitmap).toHaveBeenCalledTimes(2);
        expect(createImageBitmap).toHaveBeenLastCalledWith(expect.any(File));
    });

    it('treats a photo named oddly, or with no type at all, as the photo it is', async () => {
        for (const original of [
            photo('camera.jpg', 'image/jpg', 9 * MB),
            photo('camera.JPEG', '', 9 * MB),
            photo('screen.png', '', 6 * MB),
        ]) {
            const result = await compressImage(original, fakeEncoder().encode);

            expect(result.size).toBeLessThanOrEqual(IMAGE_TARGET_BYTES);
            expect(result.type).toBe(
                original.name.endsWith('.png') ? 'image/png' : 'image/jpeg',
            );
            expect(result.name).toBe(original.name);
        }

        const document = photo('notes.txt', '', 9 * MB);
        expect(await compressImage(document, fakeEncoder().encode)).toBe(
            document,
        );
    });
});

describe('compressing a whole form', () => {
    it('compresses every photo in it and keeps every other field, in order', async () => {
        const form = new FormData();
        form.append('name', 'Kurta');
        form.append('media[]', photo('one.jpg', 'image/jpeg', 9 * MB));
        form.append('media[]', photo('two.jpg', 'image/jpeg', 500));
        form.append('note', 'kept');

        const result = await compressFormData(form, fakeEncoder().encode);
        const entries = Array.from(result.entries());

        expect(entries.map(([key]) => key)).toEqual([
            'name',
            'media[]',
            'media[]',
            'note',
        ]);
        expect(entries[0][1]).toBe('Kurta');
        expect((entries[1][1] as File).size).toBeLessThanOrEqual(
            IMAGE_TARGET_BYTES,
        );
        expect((entries[1][1] as File).name).toBe('one.jpg');
        expect((entries[2][1] as File).size).toBe(500);
    });

    it('sends a live KYC selfie exactly as the camera took it', async () => {
        const form = new FormData();
        form.append('file', photo('selfie.jpg', 'image/jpeg', 9 * MB));
        form.append('captured_live', '1');

        expect(await compressFormData(form, fakeEncoder().encode)).toBe(form);
    });

    it('hands back the very same form when there is nothing to compress', async () => {
        const form = new FormData();
        form.append('name', 'Kurta');
        form.append('photo', photo('small.jpg', 'image/jpeg', 500));

        expect(await compressFormData(form)).toBe(form);
    });
});
