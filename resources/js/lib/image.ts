/**
 * Shrink a photo in the browser before upload: longest side at most `maxSide`
 * pixels, re-encoded as WebP (JPEG fallback), lowering quality until it fits
 * under `maxBytes`. Keeps uploads small on shop mobile data.
 */
export async function resizeImage(
    file: File,
    maxSide = 1000,
    maxBytes = 500 * 1024,
): Promise<File> {
    const bitmap = await createImageBitmap(file);
    const scale = Math.min(1, maxSide / Math.max(bitmap.width, bitmap.height));
    const width = Math.round(bitmap.width * scale);
    const height = Math.round(bitmap.height * scale);

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d');

    if (!context) {
        throw new Error('Canvas not available');
    }

    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, width, height);
    context.drawImage(bitmap, 0, 0, width, height);
    bitmap.close();

    const supportsWebp = canvas
        .toDataURL('image/webp')
        .startsWith('data:image/webp');
    const type = supportsWebp ? 'image/webp' : 'image/jpeg';

    for (const quality of [0.85, 0.75, 0.65, 0.5, 0.4]) {
        const blob = await new Promise<Blob | null>((resolve) =>
            canvas.toBlob(resolve, type, quality),
        );

        if (blob && (blob.size <= maxBytes || quality === 0.4)) {
            const name =
                file.name.replace(/\.[^.]+$/, '') +
                (type === 'image/webp' ? '.webp' : '.jpg');

            return new File([blob], name, { type });
        }
    }

    throw new Error('Could not encode image');
}
