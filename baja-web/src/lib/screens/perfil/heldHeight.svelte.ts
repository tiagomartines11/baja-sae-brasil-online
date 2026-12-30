/**
 * Keeps a box as tall as it was when a slow answer makes its content shorter,
 * so that nothing below it jumps by itself.
 *
 *     const box = new HeldHeight();
 *     <div bind:this={box.element} style:min-height={box.style}>
 *     box.press();             // the person pressed something
 *     box.beforeChange();      // the content is about to change
 *
 * Within half a second of the press the change is the answer to it, and the
 * box just takes its new height. After that it keeps the old one until
 * the next press.
 *
 * A form may be shorter than what it takes the place of, and saving it would
 * then push what is below. floor() before opening it, and noFloor() when it
 * closes: meanwhile the box is never shorter than it was.
 *
 * A long form that closes would leave a long empty box. After the change,
 * settle() takes that room away and scrolls the page by as much, so what is
 * below stays where it was on the screen.
 */
import { tick } from 'svelte';

const ANSWER_MS = 400;

export class HeldHeight {
	element = $state<HTMLElement>();
	#height = $state(0);
	#pressedAt = 0;
	#floor = 0;

	get style(): string | undefined {
		return this.#height === 0 ? undefined : `${this.#height}px`;
	}
	press(): void {
		this.#pressedAt = performance.now();
		this.#height = this.#floor;
	}
	floor(): void {
		this.#floor = this.#height = this.element?.offsetHeight ?? 0;
	}
	noFloor(): void {
		this.#floor = 0;
	}
	/**
	 * For content that may also get taller: call it before the change, and what
	 * it returns after it. The page scrolls by as much as the box grew, so what
	 * is below stays where it was on the screen. Right after a press it does nothing.
	 */
	holdBelow(): () => Promise<void> {
		const isLate = performance.now() - this.#pressedAt > ANSWER_MS;
		const bottom = this.element?.getBoundingClientRect().bottom ?? 0;
		return async () => {
			await tick();
			const grown = (this.element?.getBoundingClientRect().bottom ?? 0) - bottom;
			if (isLate && grown > 0) window.scrollBy({ top: grown, behavior: 'instant' });
		};
	}
	async settle(): Promise<void> {
		const box = this.element;
		if (!box) return; // the box itself went away with the change
		const { bottom, height } = box.getBoundingClientRect();
		this.#height = 0;
		await tick();
		const shorter = height - box.getBoundingClientRect().height;
		if (shorter <= 0) return;
		// At the top of the page there is not that much to scroll: the rest stays as room.
		const rest = Math.max(0, shorter - window.scrollY);
		if (rest > 0) this.#height = height - shorter + rest;
		await tick();
		window.scrollBy({ top: box.getBoundingClientRect().bottom - bottom, behavior: 'instant' });
	}
	beforeChange(): void {
		if (performance.now() - this.#pressedAt > ANSWER_MS) this.#height = this.element?.offsetHeight ?? 0;
	}
}
