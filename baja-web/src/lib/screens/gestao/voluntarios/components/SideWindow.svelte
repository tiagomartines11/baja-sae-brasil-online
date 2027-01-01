<!--
	A window to read something without leaving the page: at the right side of the
	screen, or the whole screen on a phone. It always has the same size, its title
	and "Fechar" stay while the inside scrolls, and nothing behind it moves. The
	browser gives the focus back to what was pressed.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';

	let { title, under = '', onclose, children, footer }: { title: string; under?: string; onclose: () => void; children: Snippet; /** At the bottom, always on the screen. */ footer?: Snippet } = $props();
	const id = $props.id();
	let dialog = $state<HTMLDialogElement>();
	let heading = $state<HTMLElement>();
	$effect(() => {
		dialog?.showModal();
		heading?.focus();
	});

	/** At once, and only once: the browser says "close" a moment later, when another window may be open already. */
	let isClosed = false;
	function close() {
		if (isClosed) return;
		isClosed = true;
		dialog?.close();
		onclose();
	}
	function cancel(event: Event) {
		event.preventDefault();
		close();
	}
</script>

<dialog bind:this={dialog} aria-labelledby="{id}-title" onclose={close} oncancel={cancel}>
	<header>
		<div>
			<h2 id="{id}-title" tabindex="-1" bind:this={heading}>{title}</h2>
			<p>{under}</p>
		</div>
		<button type="button" class="button" onclick={close}>Fechar</button>
	</header>
	<div class="inside">{@render children()}</div>
	{#if footer !== undefined}<footer>{@render footer()}</footer>{/if}
</dialog>

<style>
	dialog[open] {
		display: grid;
		grid-template-rows: auto 1fr auto;
	}
	dialog {
		width: 100vw;
		max-width: none;
		height: 100dvh;
		max-height: none;
		margin: 0;
		padding: 0;
		border: 0;
		background: var(--surface-raised);
		color: var(--ink);
	}
	dialog::backdrop {
		background: rgba(5, 10, 18, 0.55);
	}
	@media (min-width: 600px) {
		dialog {
			width: 440px;
			margin-left: auto;
			border-left: 1px solid var(--line-strong);
			box-shadow: var(--shadow-overlay);
		}
	}
	header {
		display: flex;
		align-items: start;
		justify-content: space-between;
		gap: var(--space-3);
		padding: var(--space-4) var(--space-4) var(--space-2);
		border-bottom: 1px solid var(--line);
	}
	header .button {
		flex: none;
	}
	h2 {
		font: 600 20px/26px var(--font-data);
		overflow-wrap: anywhere;
	}
	h2:focus {
		outline: none;
	}
	header p {
		min-height: 22px;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.inside {
		min-height: 0;
		overflow-y: auto;
		overscroll-behavior: contain;
		padding: var(--space-4);
	}
	footer {
		display: grid;
		gap: var(--space-2);
		padding: var(--space-3) var(--space-4) var(--space-4);
		border-top: 1px solid var(--line);
	}
</style>
