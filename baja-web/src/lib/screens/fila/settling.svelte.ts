/**
 * A short pause after what the buttons act on changed.
 *
 * Somebody who presses "Atender" twice by mistake would call two cars: after
 * the first press the panel already shows the next one. So for a second after
 * a change the buttons are off, long enough to see that it is another car.
 */
const PAUSE_MS = 1000;

export class Settling {
	isOn = $state(false);
	#timer: ReturnType<typeof setTimeout> | undefined;

	start(): void {
		this.isOn = true;
		clearTimeout(this.#timer);
		this.#timer = setTimeout(() => (this.isOn = false), PAUSE_MS);
	}
}
