<!--
	Something only some people may read: a whole CPF, a diet, why somebody's
	standing changed. It asks what for, which is written down with who read it,
	and shows it only here: closing the dialog takes it off the screen.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';

	let {
		title,
		read,
		onclose
	}: {
		title: string;
		/** Asks the server. Gives what to show, one line each. */
		read: (purpose: string) => Promise<string[]>;
		onclose: () => void;
	} = $props();

	let dialog = $state<HTMLDialogElement>();
	let purpose = $state('');
	let lines = $state.raw<string[] | null>(null);
	let isBusy = $state(false);
	let error = $state('');
	$effect(() => dialog?.showModal());

	async function ask(event: SubmitEvent) {
		event.preventDefault();
		isBusy = true;
		error = '';
		try {
			lines = await read(purpose);
		} catch (cause) {
			error = cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Não deu certo. Tente de novo em instantes.';
		} finally {
			isBusy = false;
		}
	}
</script>

<dialog bind:this={dialog} aria-labelledby="reveal-title" {onclose}>
	<h2 id="reveal-title">{title}</h2>
	{#if lines === null}
		<form onsubmit={ask}>
			<label>
				<span>Para que você precisa ver isto?</span>
				<input class="input" maxlength="120" autocomplete="off" bind:value={purpose} />
			</label>
			<p class="hint">Fica registrado quem viu, quando e para quê.</p>
			<p class="error" role="alert">{error}</p>
			<div class="actions">
				<button type="submit" class="button primary" disabled={isBusy}>Ver</button>
				<button type="button" class="button quiet" onclick={() => dialog?.close()}>Cancelar</button>
			</div>
		</form>
	{:else}
		<div class="shown" role="status">{#each lines as line, index (index)}<p>{line}</p>{/each}</div>
		<div class="actions"><button type="button" class="button" onclick={() => dialog?.close()}>Fechar</button></div>
	{/if}
</dialog>

<style>
	dialog {
		width: min(440px, calc(100vw - 2 * var(--space-4)));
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
		margin-bottom: var(--space-3);
		font: 600 20px/28px var(--font-data);
	}
	label {
		display: grid;
		gap: var(--space-1);
	}
	.hint {
		margin-top: var(--space-2);
		color: var(--ink-muted);
		font-size: 15px;
	}
	.error {
		min-height: 48px;
		margin-top: var(--space-2);
		color: var(--danger);
		font-size: 15px;
	}
	.shown p {
		margin-bottom: var(--space-2);
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	.actions {
		display: grid;
		gap: var(--space-2);
	}
</style>
