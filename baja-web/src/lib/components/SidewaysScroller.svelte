<!--
	The frame around a table. When the table is wider than the frame
	(scrolls = true) the table scrolls sideways inside it.

	Two things help the visitor notice and use that:

	1. While part of the table is hidden past the right edge, a shade and a
	   small arrow are drawn over that edge. They go away at the end.

	2. With a mouse, a sideways bar is drawn under the table. On a long table
	   it stays at the bottom of the window for as long as the table is on
	   screen, so it is always within reach; the browser's own bar, which
	   would sit at the very end of the table, is hidden instead. Phones and
	   tablets keep the browser's behaviour: the table is slid with a finger.

	Nothing here moves by itself: everything follows the visitor's scrolling.
-->
<script lang="ts">
	import { untrack, type Snippet } from 'svelte';
	import { handlePlace, hasMoreToTheRight, scrollForHandleOffset } from './sidewaysScroll.ts';

	let {
		scrolls,
		label,
		scrolledBy = $bindable(0),
		children
	}: {
		/** True when the content is wider than the room there is. */
		scrolls: boolean;
		/** What this region is, for screen readers. */
		label: string;
		/** Pixels hidden past the left edge. Whoever keeps it ("bind:") finds the table where it was, also after it was taken off the page. */
		scrolledBy?: number;
		children: Snippet;
	} = $props();

	let scroller = $state<HTMLElement>();
	let bar = $state<HTMLElement>();

	// The scroller's measurements, copied here each time they change.
	let visibleWidth = $state(0);
	let fullWidth = $state(0);
	let barWidth = $state(0);

	const moreToTheRight = $derived(scrolls && hasMoreToTheRight(scrolledBy, visibleWidth, fullWidth));
	const handle = $derived(handlePlace(scrolledBy, visibleWidth, fullWidth, barWidth));

	function measure() {
		if (!scroller) return;
		scrolledBy = scroller.scrollLeft;
		visibleWidth = scroller.clientWidth;
		fullWidth = scroller.scrollWidth;
		barWidth = bar?.clientWidth ?? 0;
	}

	// Back to where it was. Only when the table is drawn: from then on the
	// person moves it. ("untrack" reads a value without following it.)
	$effect(() => {
		if (scroller && scrolls) scroller.scrollLeft = untrack(() => scrolledBy);
	});

	// Measure at the start, and again whenever the frame or the table changes
	// size (the window is resized, or another result is chosen).
	$effect(() => {
		if (!scroller || !scrolls) return;
		measure();
		const sizeWatcher = new ResizeObserver(measure);
		sizeWatcher.observe(scroller);
		if (scroller.firstElementChild) sizeWatcher.observe(scroller.firstElementChild);
		return () => sizeWatcher.disconnect();
	});

	// Dragging the handle. While a drag is on, this holds how far inside the
	// handle the pointer grabbed it, so the handle does not jump under the pointer.
	let grabbedAt = $state<number | null>(null);

	function scrollToHandleOffset(handleOffset: number) {
		if (!scroller) return;
		scroller.scrollLeft = scrollForHandleOffset(handleOffset, visibleWidth, fullWidth, barWidth);
	}

	/** The pointer's distance from the bar's left end. */
	function positionAlongBar(event: PointerEvent): number {
		return event.clientX - (bar?.getBoundingClientRect().left ?? 0);
	}

	function startDrag(event: PointerEvent) {
		if (event.button !== 0) return;
		const pointerAt = positionAlongBar(event);
		const isOnHandle = pointerAt >= handle.offset && pointerAt <= handle.offset + handle.width;
		// Pressing the bar beside the handle brings the handle's middle to the pointer.
		grabbedAt = isOnHandle ? pointerAt - handle.offset : handle.width / 2;
		if (!isOnHandle) scrollToHandleOffset(pointerAt - grabbedAt);
		// "Capture" keeps the drag going even when the pointer leaves the bar.
		bar?.setPointerCapture(event.pointerId);
		event.preventDefault();
	}

	function drag(event: PointerEvent) {
		if (grabbedAt === null) return;
		scrollToHandleOffset(positionAlongBar(event) - grabbedAt);
	}

	function endDrag() {
		grabbedAt = null;
	}
</script>

<div class="frame" class:scrolls>
	<!-- tabindex lets keyboard users scroll sideways with the arrow keys;
	     the next line tells the checker that this is intended. -->
	<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
	<div
		class="scroller"
		role="region"
		aria-label={label}
		tabindex={scrolls ? 0 : undefined}
		bind:this={scroller}
		onscroll={measure}
	>
		{@render children()}
	</div>
	<div class="more" class:shown={moreToTheRight} aria-hidden="true"><span class="arrow"></span></div>

	{#if scrolls}
		<!-- For the mouse only. Screen readers and keyboards use the region above. -->
		<div
			class="bar"
			class:dragging={grabbedAt !== null}
			aria-hidden="true"
			bind:this={bar}
			onpointerdown={startDrag}
			onpointermove={drag}
			onpointerup={endDrag}
			onpointercancel={endDrag}
		>
			<span class="handle" style:width="{handle.width}px" style:transform="translateX({handle.offset}px)"></span>
		</div>
	{/if}
</div>

<style>
	.frame {
		position: relative;
		/* No wider than the table inside it. */
		width: fit-content;
		max-width: 100%;
	}
	.scroller {
		background: var(--surface);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		/* "clip" rounds the corners without stopping the header from sticking
		   to the top of the window while the page scrolls. */
		overflow: clip;
	}
	.scrolls .scroller {
		overflow-x: auto;
		/* Scrolling sideways here must not also pull the whole page sideways. */
		overscroll-behavior-x: contain;
	}
	/* The shade over the right edge. It lies on top of the table and lets
	   presses through, so the cells under it still work. */
	.more {
		position: absolute;
		top: 1px;
		right: 1px;
		/* Stops at the table's bottom edge, above the sideways bar if there is one. */
		height: calc(100% - 2px);
		z-index: 4;
		width: 36px;
		border-radius: 0 var(--radius-panel) var(--radius-panel) 0;
		background: linear-gradient(to right, transparent, var(--edge-shade));
		pointer-events: none;
		opacity: 0;
		transition: opacity 150ms;
	}
	.more.shown {
		opacity: 1;
	}
	/* A small arrowhead pointing right, level with the column names. */
	.arrow {
		position: absolute;
		top: 12px;
		right: 8px;
		width: 10px;
		height: 10px;
		border-top: 2px solid var(--action);
		border-right: 2px solid var(--action);
		transform: rotate(45deg);
	}

	/* The sideways bar. Not drawn for fingers (see the mouse-only rules below). */
	.bar {
		display: none;
	}
	/* "hover: hover" and "pointer: fine" together mean: a mouse or a trackpad. */
	@media (hover: hover) and (pointer: fine) {
		/* Our bar replaces the browser's, which would be out of sight at the
		   end of a long table. */
		.scrolls .scroller {
			scrollbar-width: none;
		}
		.bar {
			display: block;
			/* "sticky" + "bottom: 0": the bar sits under the table, but while
			   the table's end is below the window it stays at the window's
			   bottom edge instead. */
			position: sticky;
			bottom: 0;
			z-index: 5;
			height: 18px;
			margin-top: var(--space-1);
			border: 1px solid var(--line);
			border-radius: 9px;
			background: var(--surface-sunken);
			cursor: pointer;
			/* Dragging the handle must not select text or scroll the page. */
			touch-action: none;
			user-select: none;
		}
		.handle {
			display: block;
			height: 100%;
			border: 3px solid transparent;
			border-radius: 9px;
			background: var(--line-strong);
			background-clip: padding-box;
		}
		.bar:hover .handle,
		.bar.dragging .handle {
			background-color: var(--ink-muted);
		}
		/* The shade must not cover the bar: leave out the bar's height and its gap. */
		.scrolls .more {
			height: calc(100% - 2px - 18px - var(--space-1));
		}
	}
	@media (prefers-reduced-motion: reduce) {
		.more {
			transition: none;
		}
	}
</style>
