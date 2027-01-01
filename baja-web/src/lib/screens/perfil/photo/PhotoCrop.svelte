<!--
	Which square of the photo to use. Drag it, or use the arrow keys; the slider
	gets closer. Beside it, how small it is in a list of people.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { closest, dragged, inside, startAt, type Crop } from './crop.ts';
	import { draw, PhotoProblem, toSend } from './readPhoto.ts';

	let {
		picture,
		title = 'Ajuste a sua foto',
		errorLines,
		save,
		onclose,
		children
	}: {
		picture: ImageBitmap;
		/** HR cuts the photo of somebody else. */
		title?: string;
		/** As in ConfirmDialog. */
		errorLines?: number;
		/** Throws when it was not saved. */
		save: (photo: string) => Promise<void>;
		onclose: () => void;
		/** Something to read before the button. */
		children?: Snippet;
	} = $props();

	// svelte-ignore state_referenced_locally (another picture opens another dialog)
	let crop = $state.raw<Crop>(startAt(picture));
	let large = $state<HTMLCanvasElement>();
	let small = $state<HTMLCanvasElement>();
	let square = $state<HTMLElement>();
	$effect(() => {
		for (const canvas of [large, small]) if (canvas !== undefined) draw(canvas, picture, crop);
	});

	/** Where the finger was. Only one moves the photo: a second one does nothing. */
	let finger: { id: number; x: number; y: number } | null = null;
	function press(event: PointerEvent) {
		if (finger !== null) return;
		finger = { id: event.pointerId, x: event.clientX, y: event.clientY };
		square?.setPointerCapture(event.pointerId);
	}
	function move(event: PointerEvent) {
		if (finger?.id !== event.pointerId || square === undefined) return;
		crop = dragged(picture, crop, (event.clientX - finger.x) / square.clientWidth, (event.clientY - finger.y) / square.clientHeight);
		finger = { id: event.pointerId, x: event.clientX, y: event.clientY };
	}
	function lift(event: PointerEvent) {
		if (finger?.id === event.pointerId) finger = null;
	}

	/** The arrows move the square itself: to the right shows more of the right. */
	const ARROWS: Record<string, [number, number]> = { ArrowLeft: [0.05, 0], ArrowRight: [-0.05, 0], ArrowUp: [0, 0.05], ArrowDown: [0, -0.05] };
	function key(event: KeyboardEvent) {
		const step = ARROWS[event.key];
		if (step === undefined) return;
		event.preventDefault();
		crop = dragged(picture, crop, ...step);
	}

	async function confirm() {
		try {
			await save(toSend(picture, crop));
		} catch (cause) {
			// The dialog shows what an ApiError says, and nothing else.
			throw cause instanceof PhotoProblem ? new ApiError(cause.message, 0, null) : cause;
		}
	}
</script>

<ConfirmDialog {title} {errorLines} confirmLabel="Usar esta foto" {confirm} {onclose}>
	<p id="photo-help">Arraste para centralizar o rosto.</p>
	<!-- An "application": a screen reader leaves the arrow keys to it. No simple
	     element can be dragged both ways, so the warnings do not apply. -->
	<!-- svelte-ignore a11y_no_noninteractive_tabindex, a11y_no_noninteractive_element_interactions -->
	<div
		class="square"
		bind:this={square}
		role="application"
		aria-label="A parte da foto que vai aparecer. Use as setas para mover."
		aria-describedby="photo-help"
		tabindex="0"
		onpointerdown={press}
		onpointermove={move}
		onpointerup={lift}
		onpointercancel={lift}
		onkeydown={key}
	>
		<canvas bind:this={large} width="560" height="560"></canvas>
	</div>
	<div class="below">
		<label>
			<span>Aproximar</span>
			<input type="range" min="1" max={closest(picture)} step="any" disabled={closest(picture) === 1} value={crop.zoom} oninput={(event) => (crop = inside(picture, { ...crop, zoom: event.currentTarget.valueAsNumber }))} />
		</label>
		<div class="in-lists"><canvas bind:this={small} width="128" height="128" aria-hidden="true"></canvas><span>Nas listas</span></div>
	</div>
	{@render children?.()}
</ConfirmDialog>

<style>
	canvas {
		display: block;
		width: 100%;
		aspect-ratio: 1;
		border-radius: var(--radius-panel);
	}
	.square {
		/* On a low screen the buttons stay in sight. */
		width: clamp(180px, calc(88dvh - 480px), 100%);
		margin: var(--space-3) auto;
		cursor: grab;
		/* The finger moves the photo, and not the page. */
		touch-action: none;
	}
	.below {
		display: flex;
		align-items: center;
		gap: var(--space-4);
	}
	label {
		flex: 1;
	}
	input {
		width: 100%;
		min-height: 44px;
		accent-color: var(--link);
	}
	.in-lists {
		color: var(--ink-muted);
		font-size: 15px;
		text-align: center;
	}
	.in-lists canvas {
		width: 64px;
		margin: 0 auto;
	}
</style>
