<!--
	One subject of the profile: to read, and to edit in the same place with its
	own "Salvar" and "Cancelar". Several may be open at the same time.
-->
<script lang="ts">
	import { tick, type Snippet } from 'svelte';
	import Notice from '#lib/components/Notice.svelte';
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import { CardDraft } from '../cardDraft.svelte.ts';
	import { CARD_TEXTS, cardRows, type Card, type Profile } from '../cards.ts';
	import { HeldHeight } from '../heldHeight.svelte.ts';
	import CardFields from './CardFields.svelte';
	import PrivacyLine from './PrivacyLine.svelte';

	let {
		card,
		privacy,
		onsaved,
		onnewer,
		ondirty,
		below
	}: {
		card: Card;
		privacy: Profile['privacy'];
		onsaved: (card: Card) => void;
		/** They chose what another device saved. Nothing was saved here. */
		onnewer: (card: Card) => void;
		/** Whether something typed here would be lost. */
		ondirty: (isDirty: boolean) => void;
		/** More to read or do, under what is on file. */
		below?: Snippet;
	} = $props();

	const texts = $derived(CARD_TEXTS[card.code]);
	let draft = $state.raw<CardDraft | null>(null);
	let wasSaved = $state(false);
	let opener = $state<HTMLButtonElement>();
	const box = new HeldHeight();

	const isDirty = $derived(draft !== null && draft.changed.length > 0);
	$effect(() => ondirty(isDirty));

	const needsConfirming = $derived(card.code === 'education' && !card.is_empty && !card.data.is_confirmed);

	async function open() {
		box.press();
		wasSaved = false;
		draft = new CardDraft(card);
		await tick();
		box.element?.querySelector<HTMLElement>('input, textarea, button')?.focus();
	}
	async function close() {
		draft = null;
		await tick();
		opener?.focus({ preventScroll: true });
	}

	async function save() {
		if (draft === null) return;
		box.press();
		const current = draft;
		if (current.changed.length === 0 && card.code !== 'education') return close();
		const saved = await current.save(privacy.id);
		if (saved !== null) return show(saved);
		await tick();
		box.element?.querySelector<HTMLElement>('[aria-invalid="true"], .newer button')?.focus();
	}
	async function show(saved: Card) {
		box.beforeChange();
		wasSaved = true;
		onsaved(saved);
		await close();
	}

	let isConfirming = $state(false);
	let confirmFailure = $state('');
	/** "Continua igual": the same list saved again says that it is right. */
	async function confirmSame() {
		box.press();
		isConfirming = true;
		confirmFailure = '';
		const same = new CardDraft(card);
		const saved = await same.save(privacy.id);
		isConfirming = false;
		if (saved !== null) return show(saved);
		// Something in it is missing or wrong: they have to see it.
		if (Object.keys(same.errors).length > 0) draft = same;
		else confirmFailure = same.failure || 'Este cartão mudou. Abra a página de novo.';
	}

	async function keepMine() {
		draft?.keepMine();
		await save();
	}
	function takeNewer() {
		box.press();
		if (draft?.newer) onnewer(draft.newer);
		void close();
	}
</script>

<section class="card" aria-labelledby="card-{card.code}" data-card={card.code} bind:this={box.element} style:min-height={box.style}>
	<header>
		<h2 id="card-{card.code}">{texts.title}</h2>
		<!-- Always there, so that the button beside it does not move. -->
		<span class="saved" role="status">{wasSaved ? 'Salvo' : ''}</span>
		{#if draft === null}
			<button type="button" class="button" bind:this={opener} onclick={open}>
				{card.is_empty ? 'Adicionar' : 'Editar'}<span class="visually-hidden"> {texts.title}</span>
			</button>
		{/if}
	</header>

	{#if draft === null}
		{#if card.is_empty}
			<p class="invitation">{texts.invitation}</p>
			{#each Object.entries(card.problems) as [field, problem] (field)}<p class="missing">{problem}</p>{/each}
		{:else}
			<AnswerList rows={cardRows(card)} blank="Não informado" />
			{#if needsConfirming}
				<p class="confirm">Isto ainda está certo?</p>
				{#if !privacy.was_seen}<PrivacyLine {privacy} />{/if}
				<button type="button" class="button" disabled={isConfirming} onclick={confirmSame}>Continua igual</button>
				<p class="failure" role="alert">{confirmFailure}</p>
			{/if}
		{/if}
		{@render below?.()}
	{:else}
		<form
			novalidate
			onsubmit={(event) => {
				event.preventDefault();
				void save();
			}}
		>
			<CardFields {draft} />
			{#if !privacy.was_seen}<PrivacyLine {privacy} />{/if}
			{#if draft.newer !== null}
				<div class="newer">
					<Notice kind="warn" title="Isto mudou em outro aparelho">O que está salvo agora é:</Notice>
					<AnswerList rows={cardRows(draft.newer)} blank="Não informado" />
					<button type="button" class="button" onclick={keepMine}>Salvar o que escrevi aqui</button>
					<button type="button" class="button" onclick={takeNewer}>Ficar com o que está salvo</button>
				</div>
			{:else}
				<p class="failure" role="alert">{draft.failure}</p>
				<div class="actions">
					<button type="submit" class="button primary" disabled={draft.isSaving}>Salvar</button>
					<button
						type="button"
						class="button quiet"
						disabled={draft.isSaving}
						onclick={() => {
							box.press();
							void close();
						}}>Cancelar</button
					>
				</div>
			{/if}
		</form>
	{/if}
</section>

<style>
	.card {
		padding: var(--space-3) var(--space-4) var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface);
	}
	header {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 48px;
	}
	h2 {
		flex: 1;
		min-width: 0;
		font: 700 22px/28px var(--font-display);
	}
	.saved {
		width: 44px;
		color: var(--ok);
		font: 600 15px/20px var(--font-data);
	}
	.invitation {
		color: var(--ink-muted);
	}
	.missing {
		color: var(--danger);
		font-weight: 600;
	}
	/* The card has its own edge. */
	.card :global(dl > div:last-child) {
		border-bottom: 0;
	}
	.confirm {
		margin: var(--space-3) 0 var(--space-2);
	}
	form {
		margin-top: var(--space-2);
	}
	.failure {
		min-height: 24px;
		color: var(--danger);
		font-size: 15px;
	}
	.actions,
	.newer {
		display: grid;
		gap: var(--space-2);
	}
	@media (min-width: 600px) {
		.actions {
			display: flex;
		}
	}
</style>
