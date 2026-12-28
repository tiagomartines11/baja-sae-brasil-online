<!--
	A small window over the queue's screens: a question, or a form. It opens
	when it is created, keeps the keyboard inside, and closes with Esc.
-->
<script lang="ts">
	import { onMount, type Snippet } from 'svelte';

	let { title, onclose, children }: { title: string; onclose: () => void; children: Snippet } = $props();

	let dialog = $state<HTMLDialogElement>();
	const id = $props.id();

	onMount(() => dialog?.showModal());

	/**
	 * Closes and says so at once. The browser's own "close" event comes a
	 * moment later: a key pressed in between would open a window that this
	 * event then took away.
	 */
	let isClosed = false;
	function close(event?: Event) {
		event?.preventDefault();
		if (isClosed) return;
		isClosed = true;
		dialog?.close();
		onclose();
	}
</script>

<dialog bind:this={dialog} aria-labelledby={id} oncancel={close} onclose={close}>
	<h2 {id}>{title}</h2>
	{@render children()}
</dialog>

<style>
	dialog {
		width: min(440px, calc(100vw - 2 * var(--space-4)));
		max-height: calc(100dvh - 2 * var(--space-6));
		/* Held at the top: in the middle, growing would move everything in it. */
		margin-top: max(var(--space-6), 8vh);
		padding: var(--space-6);
		overflow-y: auto;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		background: var(--surface-raised);
		color: var(--ink);
		box-shadow: var(--shadow-overlay);
	}
	dialog::backdrop {
		background: rgba(5, 10, 18, 0.55);
	}
	h2 {
		margin-bottom: var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
</style>
