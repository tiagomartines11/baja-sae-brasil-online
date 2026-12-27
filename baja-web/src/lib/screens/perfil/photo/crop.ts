/**
 * Which square of a picture somebody chose, as numbers. Drawing it is for
 * readPhoto.ts and PhotoCrop.svelte.
 *
 * Everything is in pixels of the picture itself, never of the screen: the
 * same square goes on the page, however big it is there, and to the server.
 */

/** The server refuses a smaller one, and never enlarges. */
export const SMALLEST = 256;
/** The server keeps no more than this. */
export const LARGEST = 1200;

export interface Size {
	width: number;
	height: number;
}
/** The square: its middle, and how much closer than "as much as fits". */
export interface Crop {
	x: number;
	y: number;
	zoom: number;
}

const between = (value: number, least: number, most: number) => Math.min(Math.max(value, least), most);

/** As close as it gets: the square still has the pixels that the server asks for. */
export const closest = ({ width, height }: Size): number => between(Math.min(width, height) / SMALLEST, 1, 5);

/** The side of the square. */
export const sideOf = ({ width, height }: Size, { zoom }: Crop): number => Math.min(width, height) / zoom;

/** Where it starts: all the picture that fits. A face is above the middle of a tall one. */
export const startAt = (size: Size): Crop => inside(size, { x: size.width / 2, y: size.height * 0.4, zoom: 1 });

/** The same square, brought back if it left the picture. */
export function inside(size: Size, crop: Crop): Crop {
	const zoom = between(crop.zoom, 1, closest(size));
	const half = sideOf(size, { ...crop, zoom }) / 2;
	return { x: between(crop.x, half, size.width - half), y: between(crop.y, half, size.height - half), zoom };
}

/**
 * The picture was dragged by so much of the square: 0.5 is half of it. It
 * follows the finger, so the square goes the other way.
 */
export function dragged(size: Size, crop: Crop, right: number, down: number): Crop {
	const side = sideOf(size, crop);
	return inside(size, { ...crop, x: crop.x - right * side, y: crop.y - down * side });
}

/** How many pixels to send on each side. */
export const sentSide = (size: Size, crop: Crop): number => Math.min(LARGEST, Math.floor(sideOf(size, crop)));
