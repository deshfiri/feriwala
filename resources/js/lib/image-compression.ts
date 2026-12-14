/**
 * Photos are made smaller in the browser before they are uploaded (D66), so a
 * 10 MB phone photo goes up as well under 2 MB: quicker on mobile data, and
 * never refused for its size. The server compresses again whatever still
 * arrives larger, so this is about speed; the 2 MB guarantee lives there.
 *
 * The format never changes: a JPEG stays a JPEG, a PNG a PNG, a WebP a WebP.
 * A photo already under 2 MB, and anything that is not a photo, is sent
 * exactly as it was picked.
 */

export const IMAGE_TARGET_BYTES = 2 * 1024 * 1024;

export const IMAGE_MAX_DIMENSION = 2560;

const MIN_DIMENSION = 320;

const COMPRESSIBLE = ['image/jpeg', 'image/png', 'image/webp'];

const QUALITIES = [0.85, 0.78, 0.7, 0.62];

const SHRINK_STEP = 0.8;

type Encode = (
    bitmap: ImageBitmap,
    width: number,
    height: number,
    type: string,
    quality: number | undefined,
) => Promise<Blob | null>;

const encodeWithCanvas: Encode = (bitmap, width, height, type, quality) => {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d');

    if (context === null) {
        return Promise.resolve(null);
    }

    context.imageSmoothingQuality = 'high';
    context.drawImage(bitmap, 0, 0, width, height);

    return new Promise((resolve) => canvas.toBlob(resolve, type, quality));
};

/**
 * What the photo is. Some browsers and apps name a JPEG `image/jpg` or
 * `image/pjpeg`, or give a picked file no type at all; those are still photos
 * (2026-12-15: a thumbnail that went up whole for this reason failed on the
 * server), so the name's ending decides when the type does not.
 */
export function photoType(file: File): string | null {
    const type = file.type.toLowerCase();

    if (COMPRESSIBLE.includes(type)) {
        return type;
    }

    if (type === 'image/jpg' || type === 'image/pjpeg') {
        return 'image/jpeg';
    }

    if (type !== '') {
        return null;
    }

    const ending = file.name.toLowerCase().split('.').pop() ?? '';

    return (
        {
            jpg: 'image/jpeg',
            jpeg: 'image/jpeg',
            png: 'image/png',
            webp: 'image/webp',
        }[ending] ?? null
    );
}

export function needsCompression(file: File): boolean {
    return photoType(file) !== null && file.size > IMAGE_TARGET_BYTES;
}

/**
 * The photo opened, turned the right way up: phone photos are often stored on
 * their side with a note saying which way up they go. A browser that will not
 * open it with that request is asked again plainly (it then follows the note
 * itself, or the photo stays as stored); null when it cannot open it at all.
 */
async function openPhoto(file: File): Promise<ImageBitmap | null> {
    try {
        return await createImageBitmap(file, {
            imageOrientation: 'from-image',
        });
    } catch {
        try {
            return await createImageBitmap(file);
        } catch {
            return null;
        }
    }
}

/**
 * The photo at the largest size and best quality that fits under 2 MB, or the
 * file as it was when it needs nothing or the browser cannot read it.
 */
export async function compressImage(
    file: File,
    encode: Encode = encodeWithCanvas,
): Promise<File> {
    const type = photoType(file);

    if (
        type === null ||
        !needsCompression(file) ||
        typeof createImageBitmap !== 'function'
    ) {
        return file;
    }

    const bitmap = await openPhoto(file);

    if (bitmap === null) {
        return file;
    }

    try {
        const longest = Math.max(bitmap.width, bitmap.height);
        let scale = Math.min(1, IMAGE_MAX_DIMENSION / longest);
        let smallest: Blob | null = null;

        while (true) {
            const width = Math.max(1, Math.round(bitmap.width * scale));
            const height = Math.max(1, Math.round(bitmap.height * scale));

            for (const quality of type === 'image/png'
                ? [undefined]
                : QUALITIES) {
                const blob = await encode(bitmap, width, height, type, quality);

                // A browser that cannot write this type hands back another;
                // the original is better than a quiet change of format.
                if (blob === null || blob.type !== type) {
                    return file;
                }

                if (smallest === null || blob.size < smallest.size) {
                    smallest = blob;
                }

                if (blob.size <= IMAGE_TARGET_BYTES) {
                    return asFile(blob, file, type);
                }
            }

            if (longest * scale * SHRINK_STEP < MIN_DIMENSION) {
                return smallest !== null && smallest.size < file.size
                    ? asFile(smallest, file, type)
                    : file;
            }

            scale *= SHRINK_STEP;
        }
    } finally {
        bitmap.close();
    }
}

function asFile(blob: Blob, original: File, type: string): File {
    return new File([blob], original.name, {
        type,
        lastModified: original.lastModified,
    });
}

/**
 * The same form with every photo in it compressed, everything else, and the
 * order of the fields, unchanged. Hands back the very same form when there is
 * nothing to compress.
 */
export async function compressFormData(
    form: FormData,
    encode?: Encode,
): Promise<FormData> {
    const entries = Array.from(form.entries());

    // A live KYC selfie goes up exactly as the camera took it: it is
    // evidence, and its recorded frame size describes those very pixels.
    const live = form.get('captured_live');

    if (live === '1' || live === 'true') {
        return form;
    }

    if (
        !entries.some(
            ([, value]) => value instanceof File && needsCompression(value),
        )
    ) {
        return form;
    }

    const compressed = new FormData();

    for (const [key, value] of entries) {
        if (value instanceof File) {
            const file = await compressImage(value, encode);
            compressed.append(key, file, file.name);
        } else {
            compressed.append(key, value);
        }
    }

    return compressed;
}
