<!--
	What they did at Baja, in the sign-up. Never said: the whole card, to fill
	in. Said already: one line, and "Mudar" opens the card.
-->
<script lang="ts">
	import { site } from '#site';
	import { tick } from 'svelte';
	import type { CardOf } from '#lib/screens/perfil/cards.ts';
	import HistoryCard from '#lib/screens/perfil/components/HistoryCard.svelte';
	import { HeldHeight } from '#lib/screens/perfil/heldHeight.svelte.ts';
	import { inShort, isFilledIn } from '#lib/screens/perfil/history.ts';

	let { card, onsaved, ondirty }: { card: CardOf<'history'>; onsaved: (card: CardOf<'history'>) => void; ondirty: (isDirty: boolean) => void } = $props();

	const box = new HeldHeight();
	const isAnswered = $derived(isFilledIn(card));
	// svelte-ignore state_referenced_locally
	let isOpen = $state(!isAnswered);
	/** "Mudar" was pressed: there may be more than one thing to change, so it stays open until "Pronto". */
	let isChanging = $state(false);
	let isDirty = $state(false);
	let opener = $state<HTMLButtonElement>();

	async function open() {
		isOpen = isChanging = true;
		await tick();
		box.element?.querySelector<HTMLElement>('.card button')?.focus({ preventScroll: true });
	}
	/** What is below stays where it is on the screen. */
	async function close() {
		box.beforeChange();
		isOpen = isChanging = false;
		await tick();
		await box.settle();
		opener?.focus({ preventScroll: true });
	}
	function saved(now: CardOf<'history'>) {
		onsaved(now);
		if (!isChanging && isFilledIn(now)) void close();
	}
</script>

<div bind:this={box.element} style:min-height={box.style}>
	{#if isOpen}
		{#if !isChanging}<p class="why">Você já participou de algum evento {site.shortName}, em qualquer papel? Perguntamos uma vez só.</p>{/if}
		<HistoryCard
			{card}
			onsaved={saved}
			ondirty={(now) => {
				isDirty = now;
				ondirty(now);
			}}
		/>
		{#if isChanging}<button type="button" class="button done" disabled={isDirty || !isAnswered} onclick={close}>Pronto</button>{/if}
	{:else}
		<section aria-labelledby="history-title">
			<h3 id="history-title">Histórico no {site.shortName}</h3>
			<p>{card.data.never_took_part ? `Você disse que nunca participou de um evento ${site.shortName}.` : inShort(card.data.facts)}</p>
			<button type="button" class="button" bind:this={opener} onclick={open}>Mudar<span class="visually-hidden"> o histórico</span></button>
		</section>
	{/if}
</div>

<style>
	.why {
		margin-bottom: var(--space-3);
	}
	.done {
		margin-top: var(--space-3);
	}
	section {
		display: grid;
		grid-template-columns: minmax(0, 1fr) auto;
		align-items: center;
		column-gap: var(--space-3);
		padding: var(--space-3) var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface);
	}
	h3 {
		margin: 0;
		font: 600 17px/24px var(--font-data);
	}
	p {
		grid-column: 1;
		overflow-wrap: anywhere;
	}
	section button {
		grid-row: 1 / span 2;
		grid-column: 2;
	}
</style>
