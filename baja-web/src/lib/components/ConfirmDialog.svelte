<!--
	"Are you sure?", over the page. `confirm` may take a while and may fail:
	the dialog stays open meanwhile, and says what went wrong.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';

	let {
		title,
		confirmLabel = '',
		busyLabel = confirmLabel,
		cancelLabel = 'Cancelar',
		errorLines = 2,
		confirm,
		onclose,
		children
	}: {
		title: string;
		confirmLabel?: string;
		/** On the button while it is being done. For what takes long. */
		busyLabel?: string;
		cancelLabel?: string;
		/** The room for a message. More where the server has long ones. */
		errorLines?: number;
		/** What to do. Throws when it was not done. Without it, the dialog is only to read. */
		confirm?: () => Promise<void>;
		/** Closed, whether it was done or not. */
		onclose: () => void;
		children: Snippet;
	} = $props();

	let dialog = $state<HTMLDialogElement>();
	let isBusy = $state(false);
	let error = $state('');

	// It exists only while it is open: whoever uses it puts it in an {#if}.
	$effect(() => dialog?.showModal());

	async function press() {
		isBusy = true;
		error = '';
		try {
			await confirm?.();
			dialog?.close();
		} catch (cause) {
			if (!(cause instanceof ApiError)) error = 'Não deu certo. Tente de novo em instantes.';
			// With a field or two in the dialog, "confira os campos" is not needed.
			else error = Object.values(cause.fields).join(' ') || cause.message;
		} finally {
			isBusy = false;
		}
	}
</script>

<dialog bind:this={dialog} aria-labelledby="confirm-title" {onclose}>
	<h2 id="confirm-title">{title}</h2>
	<div class="text">{@render children()}</div>
	<!-- Always the same height, so that a message does not push the buttons. -->
	<p class="error" role="alert" style:min-height="{errorLines * 24}px">{error}</p>
	<div class="actions">
		{#if confirm !== undefined}<button type="button" class="button primary" disabled={isBusy} onclick={press}>{isBusy ? busyLabel : confirmLabel}</button>{/if}
		<button type="button" class="button quiet" disabled={isBusy} onclick={() => dialog?.close()}>{cancelLabel}</button>
	</div>
</dialog>

<style>
	dialog {
		width: min(440px, calc(100vw - 2 * var(--space-4)));
		/* A long one scrolls: its buttons are never below the screen. */
		max-height: calc(100dvh - 12vh - var(--space-4));
		margin-top: 12vh;
		padding: var(--space-6);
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
		font: 600 20px/28px var(--font-data);
	}
	.text {
		display: grid;
		gap: var(--space-3);
		margin-top: var(--space-2);
	}
	.error {
		line-height: 24px;
		margin-top: var(--space-2);
		color: var(--danger);
		font-size: 15px;
	}
	.actions {
		display: grid;
		gap: var(--space-2);
	}
</style>
