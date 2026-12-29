// Reduces a photo in the browser before upload (plan-WP-06 decision 25, Figma 44:550): drawn on a
// canvas on white (PNG transparency would turn black in JPEG), long edge at most `maxEdge`, JPEG
// quality stepped down, then the size, until it fits `targetBytes`. Never below quality 0.6 or a
// 900 px long edge (unless the caller names its own), so report text stays readable; the smallest try is returned if none fits.
// The server re-encodes every image anyway (WP-18); this only saves the patient's data.

const QUALITIES = [0.82, 0.7, 0.6];
const MIN_EDGE = 900;

function toBlob(
    canvas: HTMLCanvasElement,
    quality: number,
): Promise<Blob | null> {
    return new Promise((resolve) =>
        canvas.toBlob(resolve, 'image/jpeg', quality),
    );
}

export async function reduceImage(
    file: Blob,
    targetBytes: number,
    maxEdge = 2000,
    /** The JPEG qualities to try at each size; one quality = shrink by the size only. */
    qualities: readonly number[] = QUALITIES,
    /** The smallest long edge to go down to. */
    minEdge = MIN_EDGE,
): Promise<Blob> {
    const bitmap = await createImageBitmap(file);
    const longEdge = Math.max(bitmap.width, bitmap.height);
    let edge = Math.min(longEdge, maxEdge);
    let smallest: Blob | null = null;

    try {
        for (;;) {
            const scale = edge / longEdge;
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            const context = canvas.getContext('2d');

            if (!context) {
                return file;
            }

            context.fillStyle = 'white';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

            for (const quality of qualities) {
                const blob = await toBlob(canvas, quality);

                if (blob && (!smallest || blob.size < smallest.size)) {
                    smallest = blob;
                }

                if (blob && blob.size <= targetBytes) {
                    return blob;
                }
            }

            if (edge <= minEdge) {
                return smallest ?? file;
            }

            edge = Math.max(minEdge, Math.round(edge * 0.75));
        }
    } finally {
        bitmap.close();
    }
}
