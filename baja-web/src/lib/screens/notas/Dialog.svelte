<!--
	A window over the page. The browser keeps the keyboard inside it and gives
	it back to where the person was; "Esc" closes it.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';

	let { isOpen, title, onclose, children, wide = false }: { isOpen: boolean; title: string; onclose: () => void; children: Snippet; /** For tables and code. */ wide?: boolean } = $props();

	let dialog = $state<HTMLDialogElement>();
	const id = $props.id();

	$effect(() => {
		if (isOpen && !dialog?.open) dialog?.showModal();
		else if (!isOpen && dialog?.open) dialog.close();
	});
</script>

<dialog bind:this={dialog} class:wide aria-labelledby={id} onclose={() => isOpen && onclose()}>
	{#if isOpen}
		<h2 {id}>{title}</h2>
		{@render children()}
	{/if}
</dialog>

<style>
	dialog {
		width: min(560px, calc(100vw - 2 * var(--space-4)));
		max-height: 88vh;
		max-height: 88dvh;
		/* Held at the top: in the middle, growing would move everything in it. */
		margin-top: 6vh;
		padding: var(--space-6) var(--space-4);
		overflow-y: auto;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		background: var(--surface-raised);
		color: var(--ink);
		box-shadow: var(--shadow-overlay);
	}
	dialog.wide {
		width: min(960px, calc(100vw - 2 * var(--space-4)));
	}
	dialog::backdrop {
		background: rgba(5, 10, 18, 0.55);
	}
	h2 {
		margin-bottom: var(--space-3);
		font: 600 20px/28px var(--font-data);
	}
	dialog :global(p) {
		overflow-wrap: anywhere;
	}
	dialog :global(.actions) {
		display: grid;
		gap: var(--space-2);
		margin-top: var(--space-6);
	}
</style>
