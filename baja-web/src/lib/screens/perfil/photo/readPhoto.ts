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

/**
 * The file to send, as text (base64): that is how a file goes inside JSON.
 *
 * toDataURL and not toBlob, which looks like the better one: Chrome's toBlob
 * waits until the page has nothing else to do, for up to 5 seconds, with the
 * person looking at a button that seems to do nothing.
 */
export function toSend(picture: ImageBitmap, crop: Crop): string {
	const canvas = document.createElement('canvas');
	canvas.width = canvas.height = sentSide(picture, crop);
	draw(canvas, picture, crop);
	for (const quality of [0.88, 0.75, 0.5]) {
		// "data:image/jpeg;base64,/9j/4AAQ...": the text is after the comma.
		const text = canvas.toDataURL('image/jpeg', quality).split(',')[1] ?? '';
		// Four letters for every three bytes.
		if (text !== '' && (text.length * 3) / 4 <= MOST_BYTES) return text;
	}
	throw new PhotoProblem('Não conseguimos preparar esta foto. Escolha outra.');
}
