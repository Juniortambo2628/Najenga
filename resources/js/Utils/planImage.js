/*
 * A floor plan as an image the server keeps and Claude reads: a PDF's first
 * page drawn in the browser (pdf.js), or a photo of a paper plan, scaled so
 * its long side is at most MAX_SIDE pixels. Rooms are stored as fractions of
 * this image, so the same image is shown, read and drawn on.
 */
export const MAX_SIDE = 2400;

/** The width and height that keep the long side at most `max`. */
export function fitWithin(width, height, max = MAX_SIDE) {
    const scale = Math.min(1, max / Math.max(width, height));
    return { width: Math.round(width * scale), height: Math.round(height * scale) };
}

export const isPdf = (file) => file?.type === 'application/pdf' || /\.pdf$/i.test(file?.name || '');

function canvasToBlob(canvas, type, quality) {
    return new Promise((resolve, reject) => {
        canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('The plan could not be turned into an image.'))), type, quality);
    });
}

async function pdfToImage(file) {
    const [pdfjs, worker] = await Promise.all([import('pdfjs-dist'), import('pdfjs-dist/build/pdf.worker.min.mjs?url')]);
    pdfjs.GlobalWorkerOptions.workerSrc = worker.default;
    const pdf = await pdfjs.getDocument({ data: await file.arrayBuffer() }).promise;
    const page = await pdf.getPage(1);
    const base = page.getViewport({ scale: 1 });
    const { width } = fitWithin(base.width * 4, base.height * 4);
    const viewport = page.getViewport({ scale: width / base.width });
    const canvas = document.createElement('canvas');
    canvas.width = Math.round(viewport.width);
    canvas.height = Math.round(viewport.height);
    const context = canvas.getContext('2d');
    context.fillStyle = '#ffffff';
    context.fillRect(0, 0, canvas.width, canvas.height);
    await page.render({ canvasContext: context, viewport }).promise;
    // Line drawings stay sharp, and small, as PNG.
    return { blob: await canvasToBlob(canvas, 'image/png'), width: canvas.width, height: canvas.height, name: 'plan.png' };
}

async function photoToImage(file) {
    const bitmap = await createImageBitmap(file);
    const { width, height } = fitWithin(bitmap.width, bitmap.height);
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    canvas.getContext('2d').drawImage(bitmap, 0, 0, width, height);
    return { blob: await canvasToBlob(canvas, 'image/jpeg', 0.9), width, height, name: 'plan.jpg' };
}

/** A PDF or image file as { blob, width, height, name }. */
export function fileToPlanImage(file) {
    return isPdf(file) ? pdfToImage(file) : photoToImage(file);
}

/** An uploaded drawing (by its URL) as { blob, width, height, name }. */
export async function urlToPlanImage(url, mimeType) {
    const response = await fetch(url, { credentials: 'same-origin' });
    if (!response.ok) throw new Error('The drawing could not be opened.');
    const blob = await response.blob();
    return fileToPlanImage(new File([blob], mimeType === 'application/pdf' ? 'drawing.pdf' : 'drawing', { type: mimeType || blob.type }));
}

/** An image's width and height, by loading it. */
export function imageSize(url) {
    return new Promise((resolve, reject) => {
        const img = new Image();
        img.onload = () => resolve({ width: img.naturalWidth, height: img.naturalHeight });
        img.onerror = () => reject(new Error('The image could not be opened.'));
        img.src = url;
    });
}
