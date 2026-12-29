<!--
	Before a code or a formula's name is changed, or something is removed: who
	uses it, and which scores stay behind. "Manter" has the keyboard when the
	window opens, so Enter alone changes nothing.
-->
<script lang="ts" module>
	import type { Use } from './provaModel.ts';

	export interface Change {
		what: 'field' | 'group' | 'formula' | 'repetitions';
		/** The code, or the name, it has now. */
		from: string;
		/** Null to remove it. */
		to: string | null;
		/** Null when the server cannot tell, because something else is wrong in the text. */
		use: Use | null;
		/** Why the formulas cannot follow; '' when they can. */
		onlyTheCode: string;
		/** Puts back what the box showed. */
		keep: () => void;
		go: (alsoFormulas: boolean) => void;
	}
</script>

<script lang="ts">
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import { count, namesList, scoresList, usePlaces } from './texts.ts';

	let { change, onclose }: { change: Change | null; onclose: () => void } = $props();

	let isRead = $state(false);
	let isMissing = $state(false);
	let keepButton = $state<HTMLButtonElement>();
	$effect(() => {
		if (change === null) return;
		isRead = isMissing = false;
		keepButton?.focus();
	});

	const title = $derived.by(() => {
		if (change === null) return '';
		const { what, from, to } = change;
		if (what === 'repetitions') return `Repetir menos vezes: ${from}`;
		if (to !== null) return what === 'field' ? `Trocar o código ${from} por ${to}` : `Trocar o nome ${from} por ${to}`;
		return what === 'field' ? `Remover o campo ${from}` : what === 'group' ? `Remover o grupo ${from}` : `Remover a fórmula ${from}`;
	});
	const formulas = $derived(change?.use?.formulas ?? []);
	const elsewhere = $derived(change?.use?.elsewhere ?? []);
	const cars = $derived(change?.use?.cars ?? 0);

	function keep() {
		change?.keep();
		onclose();
	}
	function go(alsoFormulas: boolean) {
		isMissing = cars > 0 && !isRead;
		if (isMissing) return;
		const chosen = change;
		onclose();
		chosen?.go(alsoFormulas);
	}
</script>

<Dialog isOpen={change !== null} {title} onclose={keep}>
	{#if change !== null}
		{#if change.use === null}
			<p>Há um erro na configuração que não deixa ver quem usa {change.from}. Corrija antes o que está em "Problemas", ou confira você mesmo as fórmulas e os resultados depois.</p>
		{:else}
			<dl>
				<dt>Nesta prova: {formulas.length === 0 ? 'nenhuma fórmula usa' : count(formulas.length, 'fórmula', 'fórmulas')}</dt>
				{#each formulas as { path, names } (path.join())}<dd>{path[1]} usa {namesList(names)}</dd>{/each}
				<dt>Fora daqui: {elsewhere.length === 0 ? 'nada usa' : `${usePlaces(elsewhere)}, que você precisa corrigir depois`}</dt>
				{#each elsewhere as { kind, id, name, places } (kind + id)}
					<dd>{name}: {#each places as { where, names }, index (index)}{index > 0 ? '; ' : ''}{where} usa {namesList(names)}{/each}</dd>
				{/each}
			</dl>
			{#if cars > 0}
				<p class="scores">
					{#if change.what === 'repetitions'}
						<strong>Já há notas no que vai sair: {scoresList(change.use.scores)}.</strong>
					{:else}
						<strong>{count(cars, 'carro já tem', 'carros já têm')} nota em {change.from}.</strong>
					{/if}
					{#if change.to !== null}
						As notas não acompanham o código novo: o campo {change.to} começa vazio, e os pontos desses carros mudam.
					{:else}
						As fórmulas deixam de ler essas notas, e os pontos desses carros podem mudar.
					{/if}
				</p>
			{/if}
		{/if}
		{#if change.to !== null && change.what === 'field'}
			<p>Só quer mudar o que o juiz lê? Troque o nome: isso não mexe em nada.</p>
		{/if}
		{#if change.onlyTheCode !== '' && formulas.length > 0}<p>{change.onlyTheCode}</p>{/if}
		{#if cars > 0}
			<label class="read"><input type="checkbox" bind:checked={isRead} /> Entendi que essas notas ficam para trás</label>
			<p class="missing" role="alert">{isMissing && !isRead ? 'Marque a caixa acima para continuar.' : ''}</p>
		{/if}
		<div class="buttons">
			<button type="button" class="button primary" bind:this={keepButton} onclick={keep}>Manter {change.what === 'repetitions' ? 'como está' : change.from}</button>
			{#if change.to === null}
				<button type="button" class="button" onclick={() => go(false)}>{change.what === 'repetitions' ? 'Repetir menos vezes' : 'Remover'}</button>
			{:else}
				<button type="button" class="button" onclick={() => go(false)}>{change.what === 'field' ? 'Trocar só o código' : 'Trocar só o nome'}</button>
				{#if formulas.length > 0 && change.onlyTheCode === ''}
					<button type="button" class="button" onclick={() => go(true)}>Trocar também {formulas.length === 1 ? 'na fórmula' : `nas ${formulas.length} fórmulas`}</button>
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
	.scores {
		padding: var(--space-3);
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
	.read {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 44px;
		margin-top: var(--space-3);
		font: 600 16px/24px var(--font-data);
	}
	.read input {
		flex: none;
		width: 22px;
		height: 22px;
		accent-color: var(--action);
	}
	p.missing {
		min-height: 24px;
		margin: 0;
		color: var(--danger);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin-top: var(--space-3);
	}
</style>
