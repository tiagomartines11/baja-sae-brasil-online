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
 */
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
	beforeChange(): void {
		if (performance.now() - this.#pressedAt > ANSWER_MS) this.#height = this.element?.offsetHeight ?? 0;
	}
}
