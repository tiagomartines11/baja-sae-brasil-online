/**
 * From a file on somebody's device to a picture we can draw, and back to a
 * file to send.
 *
 * Nothing here has an address: the picture is only drawn on a canvas, so the
 * page's Content-Security-Policy stays as it is. What is sent is a new JPEG,
 * without where and when the photo was taken. The server checks it again.
 */
import { SMALLEST, sentSide, sideOf, type Crop } from './crop.ts';

/** What the browser offers to choose from. An iPhone gives a JPEG when asked for these. */
export const ACCEPTED = 'image/jpeg,image/png,image/webp';
/** nginx takes 1 MB for a whole request. */
const MOST_BYTES = 700_000;

/** Why a file was not taken, in words for the person. */
export class PhotoProblem extends Error {}

/** Standing up, also when the phone stored it lying down. */
export async function readPhoto(file: Blob): Promise<ImageBitmap> {
	const picture = await createImageBitmap(file, { imageOrientation: 'from-image' }).catch(() => {
		throw new PhotoProblem('Não conseguimos abrir este arquivo. Escolha uma foto em JPEG, PNG ou WebP.');
	});
	if (Math.min(picture.width, picture.height) < SMALLEST) {
		picture.close();
		throw new PhotoProblem('Esta foto é pequena demais. Escolha uma com pelo menos 256 pixels de cada lado.');
	}
	return picture;
}

/** The chosen square, on all of the canvas. */
export function draw(canvas: HTMLCanvasElement, picture: ImageBitmap, crop: Crop): void {
	const context = canvas.getContext('2d');
	if (context === null) return;
	const side = sideOf(picture, crop);
	// A JPEG has no "transparent": without this it would be black.
	context.fillStyle = '#fff';
	context.fillRect(0, 0, canvas.width, canvas.height);
	context.imageSmoothingQuality = 'high';
	context.drawImage(picture, crop.x - side / 2, crop.y - side / 2, side, side, 0, 0, canvas.width, canvas.height);
}

/** As text, which is how a file goes inside JSON. */
export function asBase64(file: Blob): Promise<string> {
	return new Promise((done, failed) => {
		const reader = new FileReader();
		// "data:image/jpeg;base64,/9j/4AAQ...": the text is after the comma.
		reader.onload = () => done(String(reader.result).split(',')[1] ?? '');
		reader.onerror = () => failed(new PhotoProblem('Não conseguimos preparar esta foto. Escolha outra.'));
		reader.readAsDataURL(file);
	});
}

/** The file to send. */
export async function toSend(picture: ImageBitmap, crop: Crop): Promise<Blob> {
	const canvas = document.createElement('canvas');
	canvas.width = canvas.height = sentSide(picture, crop);
	draw(canvas, picture, crop);
	for (const quality of [0.88, 0.75, 0.5]) {
		const file = await new Promise<Blob | null>((done) => canvas.toBlob(done, 'image/jpeg', quality));
		if (file !== null && file.size <= MOST_BYTES) return file;
	}
	throw new PhotoProblem('Não conseguimos preparar esta foto. Escolha outra.');
}
