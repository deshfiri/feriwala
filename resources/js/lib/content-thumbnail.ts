import { captureFrame } from '@/components/learning/detect-duration';

/** The longest side of the small picture a list shows. */
const SIDE = 480;

/**
 * A small picture of an image or a video, drawn in the browser before the file is
 * sent, so a list never has to load an original. Null when the browser cannot
 * read the file; a list then shows an icon.
 */
export async function thumbnailOf(file: File): Promise<Blob | null> {
    try {
        if (file.type.startsWith('image/')) {
            return await shrink(file);
        }

        if (!file.type.startsWith('video/')) {
            return null;
        }

        const url = URL.createObjectURL(file);

        try {
            const frame = await captureFrame(url);

            return frame === null ? null : await shrink(frame);
        } finally {
            URL.revokeObjectURL(url);
        }
    } catch {
        return null;
    }
}

async function shrink(picture: Blob): Promise<Blob | null> {
    const bitmap = await createImageBitmap(picture);

    try {
        const scale = Math.min(1, SIDE / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));

        const context = canvas.getContext('2d');

        if (context === null) {
            return null;
        }

        // A see-through logo on white, not on the black a JPEG would give it.
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

        return await new Promise((resolve) =>
            canvas.toBlob(resolve, 'image/jpeg', 0.82),
        );
    } finally {
        bitmap.close();
    }
}
