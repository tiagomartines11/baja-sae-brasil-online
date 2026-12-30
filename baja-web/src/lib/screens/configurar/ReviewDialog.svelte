<!--
	The last step before a save: what was changed in the config, what the check
	says, and what changes in the results.
-->
<script lang="ts">
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import Changes from './Changes.svelte';
	import type { ConfigAnswer, Content, Kind } from './configApi.ts';
	import ContentDiff from './ContentDiff.svelte';
	import { inOrder, problemLabel } from './texts.ts';

	let {
		answer,
		kind,
		before,
		after,
		busy,
		error,
		onsave,
		onclose
	}: {
		/** The check's; null while there is nothing to review. */
		answer: ConfigAnswer | null;
		kind: Kind;
		/** Null for a new config. */
		before: Content | null;
		after: Content;
		busy: boolean;
		/** Why the save did not happen. */
		error: string;
		onsave: () => void;
		onclose: () => void;
	} = $props();

	const nothingTyped = $derived(before !== null && before.name === after.name && before.text === after.text && before.provas.join() === after.provas.join());

	function save(event: SubmitEvent) {
		event.preventDefault();
		if (!busy) onsave();
	}
</script>

<Dialog isOpen={answer !== null} wide title={before === null ? 'Conferir antes de criar' : 'Conferir antes de salvar'} {onclose}>
	{#if answer !== null}
		<form onsubmit={save}>
			{#if before !== null}
				<h3>O que você mudou</h3>
				<ContentDiff {before} {after} nothing="Você não mudou nada." />
			{/if}

			{#if answer.problems.length > 0}
				<h3>Avisos</h3>
				<p class="muted">Não impedem de salvar.</p>
				<ul>
					{#each inOrder(answer.problems) as problem, index (index)}
						<li><strong>{problemLabel(problem)}</strong>{problem.is_new ? '' : ' (já existia)'}{problem.line === null ? '' : `, linha ${problem.line}`}: {problem.where === '' ? '' : `${problem.where}. `}{problem.message}</li>
					{/each}
				</ul>
			{/if}

			<h3>O que muda nos resultados</h3>
			{#if before === null}
				<p>Nada por enquanto: {kind === 'prova' ? 'a prova nova não tem notas.' : 'um resultado novo só acrescenta uma página.'}</p>
			{:else if kind === 'menu'}
				<p>Nada: o menu só muda os links do site de resultados.</p>
			{:else if answer.changes === null}
				<p>Não é possível calcular o que muda enquanto o erro antigo não for corrigido.</p>
			{:else}
				<p class="muted">Comparado com o que está publicado agora.</p>
				<Changes changes={answer.changes} />
			{/if}

			{#if !nothingTyped}<p class="save-error" role="alert">{error}</p>{/if}
			<div class="buttons">
				{#if !nothingTyped}
					<button type="submit" class="button primary" aria-disabled={busy}>{busy ? 'Salvando…' : before === null ? 'Criar' : 'Salvar'}</button>
				{/if}
				<button type="button" class="button" onclick={onclose}>Voltar ao texto</button>
			</div>
		</form>
	{/if}
</Dialog>

<style>
	h3 {
		margin: var(--space-6) 0 var(--space-1);
		font: 600 18px/24px var(--font-data);
	}
	h3:first-child {
		margin-top: 0;
	}
	.muted {
		color: var(--ink-muted);
		font-size: 15px;
	}
	ul {
		margin: var(--space-1) 0 0;
		padding-left: var(--space-6);
	}
	li {
		overflow-wrap: anywhere;
	}
	.save-error {
		color: var(--danger);
		min-height: 48px;
		padding-top: var(--space-3);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
	}
	.primary {
		min-width: 128px;
	}
</style>
