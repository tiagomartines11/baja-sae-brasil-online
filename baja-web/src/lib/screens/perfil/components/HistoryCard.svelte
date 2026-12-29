<!--
	"Histórico no Baja": what we recorded and what the person added, one block
	for each event with everything they did there.

	They change only what is theirs. About ours they can say that something is
	wrong, and HR looks at it.
-->
<script lang="ts">
	import { site } from '#site';
	import { onMount, tick } from 'svelte';
	import type { components } from '#lib/api/app-api.d.ts';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import type { CardOf } from '../cards.ts';
	import { CARD_TEXTS, RESULT_TEXTS } from '../cards.ts';
	import { HeldHeight } from '../heldHeight.svelte.ts';
	import { activityName, byEvent, eventName, type Fact } from '../history.ts';
	import HistoryForm from './HistoryForm.svelte';

	type HistoryCard = CardOf<'history'>;

	let { card, onsaved, ondirty }: { card: HistoryCard; onsaved: (card: HistoryCard) => void; ondirty: (isDirty: boolean) => void } = $props();

	const texts = CARD_TEXTS.history;
	const box = new HeldHeight();
	let options = $state.raw<components['schemas']['HistoryOptions'] | null>(null);
	/** What the form is about: a fact, a new one, or nothing (closed). */
	let editing = $state.raw<Fact | 'new' | null>(null);
	let asking = $state.raw<{ about: 'remove' | 'mistake'; fact: Fact } | null>(null);
	let mistake = $state('');
	let isBusy = $state(false);
	let failure = $state('');
	let adder = $state<HTMLButtonElement>();
	$effect(() => ondirty(editing !== null));

	// Asked for with the card, and the form can be opened once it is here: a list
	// that arrives in an open form pushes "Salvar" away from the finger. Until
	// then the buttons are off, but not `disabled`: the sign-up may send the
	// focus here, and a disabled button cannot have it.
	const readOptions = () => session.get<components['schemas']['HistoryOptions']>('/profile/history/options');
	let isLoading = $state(true);
	onMount(async () => {
		try {
			options = await readOptions();
		} catch {
			// Opening the form asks again, and says what is wrong.
		} finally {
			isLoading = false;
		}
	});

	const facts = $derived(card.data.facts);
	const isLocked = $derived(isBusy || editing !== null);
	/** For the buttons, which are many and alike. */
	const nameOf = (fact: Fact) => `${activityName(fact)}, em ${eventName(fact)}`;

	function certaintyOf(fact: Fact): string {
		if (fact.is_disputed) return 'Você avisou que há um erro. Vamos conferir.';
		return fact.is_settled ? `${fact.certainty}. Você perguntou, e conferimos: está certo.` : fact.certainty;
	}

	async function edit(what: Fact | 'new') {
		if (isLoading) return;
		box.press();
		failure = '';
		editing = what;
		await tick();
		box.element?.querySelector<HTMLElement>('select')?.focus();
		try {
			options ??= await readOptions();
		} catch (cause) {
			box.beforeChange();
			editing = null;
			failure = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
		}
	}
	async function finish(saved: HistoryCard | null) {
		box.beforeChange();
		editing = null;
		if (saved !== null) onsaved(saved);
		await tick();
		await box.settle();
		adder?.focus({ preventScroll: true });
	}

	async function change(method: 'POST' | 'PUT' | 'DELETE', path: string, body: Record<string, unknown>) {
		const answer = await session.send<{ card: HistoryCard }>(method, `/profile/history${path}`, body);
		box.beforeChange();
		onsaved(answer.card);
	}
	async function setNever(never: boolean) {
		box.press();
		isBusy = true;
		failure = '';
		try {
			await change('PUT', '/never', { never });
		} catch (cause) {
			failure = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
		} finally {
			isBusy = false;
		}
	}
	function ask(about: 'remove' | 'mistake', fact: Fact) {
		mistake = '';
		asking = { about, fact };
	}
	async function confirmAsked() {
		if (asking === null) return;
		box.press();
		if (asking.about === 'remove') return change('DELETE', '', { id: asking.fact.id });
		if (mistake.trim() === '') throw new ApiError('Escreva o que está errado.', 422, null);
		await change('POST', '/mistake', { id: asking.fact.id, text: mistake.trim() });
	}
</script>

<section class="card" aria-labelledby="card-history" data-card="history" bind:this={box.element} style:min-height={box.style}>
	<header>
		<h2 id="card-history">{texts.title}</h2>
		{#if editing === null}
			<button type="button" class="button" bind:this={adder} disabled={isBusy} aria-disabled={isLoading} onclick={() => edit('new')}>Adicionar<span class="visually-hidden"> ao histórico</span></button>
		{/if}
	</header>

	{#if facts.length === 0 && editing === null}
		<p class="invitation">{card.data.never_took_part ? `Você disse que nunca participou de um evento ${site.shortName}.` : texts.invitation}</p>
		<button type="button" class="button never" disabled={isBusy} onclick={() => setNever(!card.data.never_took_part)}>
			{card.data.never_took_part ? 'Já participei' : 'Nunca participei'}
		</button>
	{/if}

	{#if facts.length > 0}
		<!-- Other lines are another list: what is left does not slide up. -->
		{#key facts.map(({ id }) => id).join()}<ul>
			{#each byEvent(facts) as block (block.key)}
				<li class="event">
					<h3>{block.name}</h3>
					<ul>
						{#each block.facts as fact (fact.id)}
							<li>
								<span class="activity">{activityName(fact)}</span>
								<span class="certainty">{#if fact.result !== null}{RESULT_TEXTS[fact.result]}. {/if}{certaintyOf(fact)}</span>
								<!-- While the form is open their room stays, so that no line changes height. -->
								<div class="own" class:away={editing !== null}>
									{#if fact.is_own}
										<button type="button" class="as-link" disabled={isLocked} aria-disabled={isLoading} onclick={() => edit(fact)}>Corrigir<span class="visually-hidden"> {nameOf(fact)}</span></button>
										<button type="button" class="as-link" disabled={isLocked} onclick={() => ask('remove', fact)}>Remover<span class="visually-hidden"> {nameOf(fact)}</span></button>
									{:else if !fact.is_disputed}
										<button type="button" class="as-link" disabled={isLocked} onclick={() => ask('mistake', fact)}>Está errado<span class="visually-hidden">: {nameOf(fact)}</span></button>
									{/if}
								</div>
							</li>
						{/each}
					</ul>
				</li>
			{/each}
		</ul>{/key}
	{/if}

	{#if editing !== null}
		<HistoryForm
			fact={editing === 'new' ? null : editing}
			{facts}
			{options}
			onsaved={finish}
			oncancel={() => {
				box.press();
				void finish(null);
			}}
		/>
	{/if}
	<p class="failure" role="alert">{failure}</p>
</section>

{#if asking !== null}
	<ConfirmDialog
		title={asking.about === 'remove' ? `Remover ${nameOf(asking.fact)}?` : `O que está errado em ${nameOf(asking.fact)}?`}
		confirmLabel={asking.about === 'remove' ? 'Remover' : 'Enviar'}
		confirm={confirmAsked}
		onclose={() => (asking = null)}
	>
		{#if asking.about === 'remove'}
			<p>Você pode adicionar de novo quando quiser.</p>
		{:else}
			<label for="mistake">Conte o que deveria estar escrito. Alguém da organização confere.</label>
			<textarea id="mistake" class="input" rows="3" maxlength="500" bind:value={mistake}></textarea>
		{/if}
	</ConfirmDialog>
{/if}

<style>
	.card {
		padding: var(--space-3) var(--space-4) 0;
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
	.invitation {
		color: var(--ink-muted);
	}
	.never {
		min-width: 170px;
		margin-top: var(--space-3);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.event {
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	.event:last-child {
		border-bottom: 0;
	}
	h3 {
		font: 600 17px/24px var(--font-data);
	}
	.event li {
		display: grid;
		padding: var(--space-1) 0 0 var(--space-4);
	}
	.certainty {
		color: var(--ink-muted);
		font-size: 15px;
	}
	/* As tall with its button as after the button has gone. */
	.own {
		display: flex;
		min-height: 44px;
		gap: var(--space-6);
	}
	.away {
		visibility: hidden;
	}
	.failure {
		min-height: 24px;
		color: var(--danger);
		font-size: 15px;
	}
</style>
