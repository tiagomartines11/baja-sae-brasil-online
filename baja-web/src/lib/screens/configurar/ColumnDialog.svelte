<!--
	Before a column gets another title or is removed: who reads it. "Manter"
	has the keyboard when the window opens, so Enter alone changes nothing.
	Only this resultado can be changed along. An award never is: the window
	says which ones somebody has to correct.
-->
<script lang="ts" module>
	import type { ColumnUse } from './resultadoModel.ts';

	export interface ColumnChange {
		from: string;
		/** Null to remove it. */
		to: string | null;
		/** Null when the server cannot tell, because something else is wrong in the text. */
		use: ColumnUse | null;
		/** The awards that read it, and in how many categories. */
		awards: { name: string | null; categories: number }[];
		/** Where it is used here, in words. */
		places: string[];
		/** Why the others cannot follow; '' when they can. */
		onlyTheTitle: string;
		/** Puts back what the box showed. */
		keep: () => void;
		go: (alsoHere: boolean) => void;
	}
</script>

<script lang="ts">
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import { count } from './texts.ts';

	let { change, onclose }: { change: ColumnChange | null; onclose: () => void } = $props();

	let keepButton = $state<HTMLButtonElement>();
	$effect(() => {
		if (change !== null) keepButton?.focus();
	});
	const called = (title: string) => (title === '' ? 'sem título' : `"${title}"`);
	function keep() {
		change?.keep();
		onclose();
	}
	function go(alsoHere: boolean) {
		const chosen = change;
		onclose();
		chosen?.go(alsoHere);
	}
</script>

<Dialog isOpen={change !== null} title={change === null ? '' : change.to === null ? `Remover a coluna ${called(change.from)}` : `Trocar o título ${called(change.from)} por ${called(change.to)}`} onclose={keep}>
	{#if change !== null}
		{#if change.use === null}
			<p>Há um erro na configuração que não deixa ver quem usa esta coluna. Corrija antes o que está em "Problemas", ou confira você mesmo depois.</p>
		{:else}
			<dl>
				<dt>Neste resultado: {change.places.length === 0 ? 'nada usa' : count(change.places.length, 'lugar', 'lugares')}</dt>
				{#each change.places as place, index (index)}<dd>{place}</dd>{/each}
				{#if change.awards.length > 0}
					<dt>Premiações que você precisa corrigir depois:</dt>
					{#each change.awards as { name, categories }, index (index)}<dd>{name ?? 'Uma premiação que ainda não foi publicada'}: {count(categories, 'categoria', 'categorias')}</dd>{/each}
				{:else}
					<dt>Premiações: nenhuma usa</dt>
				{/if}
			</dl>
		{/if}
		{#if change.awards.length > 0}<p class="warning">Esta tela não muda as premiações. Até alguém corrigir, elas ficam sem o valor desta coluna{change.to === null ? '' : ', que procuram pelo título'}.</p>{/if}
		{#if change.onlyTheTitle !== ''}<p>{change.onlyTheTitle}</p>{/if}
		<div class="buttons">
			<button type="button" class="button primary" bind:this={keepButton} onclick={keep}>Manter {called(change.from)}</button>
			{#if change.to === null}
				<button type="button" class="button" onclick={() => go(false)}>Remover</button>
			{:else}
				<button type="button" class="button" onclick={() => go(false)}>Trocar só o título</button>
				{#if change.places.length > 0 && change.onlyTheTitle === ''}
					<button type="button" class="button" onclick={() => go(true)}>Trocar também {change.places.length === 1 ? 'no lugar que usa' : `nos ${change.places.length} lugares`}</button>
				{/if}
			{/if}
		</div>
	{/if}
</Dialog>

<style>
	dl {
		margin: 0;
	}
	dt {
		font: 600 16px/24px var(--font-data);
	}
	dd {
		margin: 0 0 0 var(--space-4);
		color: var(--ink-muted);
		overflow-wrap: anywhere;
	}
	dt:not(:first-child),
	p:not(:first-child) {
		margin-top: var(--space-3);
	}
	.warning {
		padding: var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin-top: var(--space-4);
	}
</style>
