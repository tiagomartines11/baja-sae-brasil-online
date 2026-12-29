<!--
	A button that changes the queue.

	When it cannot be used it stays where it is, grey, and a press does
	nothing. It is not "disabled" for the browser: that would take the
	keyboard away from it, and somebody without a mouse would have to start
	again from the top of the page after every action.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';

	let {
		onpress,
		isOff = false,
		kind = '',
		label,
		children
	}: {
		onpress: () => void;
		isOff?: boolean;
		kind?: '' | 'primary' | 'quiet';
		/** For screen readers, when the text alone does not say which car it is about. */
		label?: string;
		children: Snippet;
	} = $props();
</script>

<button type="button" class="button {kind}" class:off={isOff} aria-disabled={isOff} aria-label={label} onclick={() => !isOff && onpress()}>
	{@render children()}
</button>

<style>
	button {
		min-height: var(--size-touch);
		/* A phone would wait to see whether a second tap makes it a zoom. */
		touch-action: manipulation;
	}
	.off {
		opacity: 0.45;
		cursor: default;
	}
</style>
