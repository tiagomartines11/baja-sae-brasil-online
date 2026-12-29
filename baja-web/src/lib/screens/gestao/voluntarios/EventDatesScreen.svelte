<!--
	The names, the dates and the deadlines of an event, on one page. Before
	saving, HR reads what the change does to people who already signed up.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { askBeforeLeaving } from '#lib/screens/perfil/askBeforeLeaving.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import DateLine from './components/DateLine.svelte';
	import { EventDatesEditor, type EventDates, type EventDatesReview } from './eventDates.svelte.ts';
	import type { SetupEvent } from './setup.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, event }: { program: ManagedProgram; event: SetupEvent } = $props();
	const screen = loadScreen<EventDates>(() => `${API}/setup/dates?prog=${program.id}&event=${event.id}`);
	const editor = $derived(screen.data === null ? null : new EventDatesEditor(screen.data));
	askBeforeLeaving(() => editor?.isDirty ?? false);

	let isBusy = $state(false);
	let error = $state('');
	let review = $state.raw<EventDatesReview | null>(null);
	let news = $state.raw<EventDates | null>(null);

	async function ask(now: EventDatesEditor) {
		error = now.problem;
		if (error !== '') return;
		isBusy = true;
		try {
			review = await session.send<EventDatesReview>('POST', `${API}/setup/dates/review?prog=${program.id}`, { event: event.id, change: now.change });
		} catch (cause) {
			error = cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Não deu certo. Tente de novo em instantes.';
		} finally {
			isBusy = false;
		}
	}
	async function save(now: EventDatesEditor, seen: string) {
		news = await session.send<EventDates>('POST', `${API}/setup/dates?prog=${program.id}`, { event: event.id, change: now.change, seen });
	}
	function closed() {
		review = null;
		if (news !== null) screen.data = news;
		news = null;
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#if editor !== null}{@render form(editor)}{/if}
</LoadedPage>

{#snippet form(now: EventDatesEditor)}
	{@const mayChange = now.source.campaigns.some(({ may_change }) => may_change)}
	{#if !mayChange}<Notice kind="info" title="As inscrições já foram abertas">Agora só o RH de voluntários muda os nomes, as datas e os prazos.</Notice>{/if}
	<form
		novalidate
		onsubmit={(submit) => {
			submit.preventDefault();
			void ask(now);
		}}
	>
		<label class="name"><span>Nome do evento</span><input class="input" maxlength="120" disabled={!now.source.may_rename} value={now.value('name:0', now.source.name)} oninput={(input) => now.set('name:0', input.currentTarget.value)} /></label>
		{#each now.source.campaigns as campaign (campaign.id)}
			<fieldset disabled={!campaign.may_change}>
				<legend>{campaign.name}</legend>
				<label class="name"><span>Nome desta inscrição</span><input class="input" maxlength="120" value={now.value(`campaign:${campaign.id}`, campaign.name)} oninput={(input) => now.set(`campaign:${campaign.id}`, input.currentTarget.value)} /></label>
				<h3>Inscrições</h3>
				<DateLine hidesSame label="Abrem" kind="datetime-local" before={campaign.opens_at} value={now.value(`opens:${campaign.id}`, campaign.opens_at)} onchange={(typed) => now.set(`opens:${campaign.id}`, typed)} />
				<DateLine hidesSame label="Fecham" kind="datetime-local" before={campaign.closes_at} value={now.value(`closes:${campaign.id}`, campaign.closes_at)} onchange={(typed) => now.set(`closes:${campaign.id}`, typed)} />
				{#each campaign.rounds as round (round.id)}
					<h3>{round.name}</h3>
					<label class="name"><span>Nome desta parte</span><input class="input" maxlength="120" value={now.value(`round:${round.id}`, round.name)} oninput={(input) => now.set(`round:${round.id}`, input.currentTarget.value)} /></label>
					<DateLine hidesSame label="Primeiro dia" before={round.from} value={now.value(`from:${round.id}`, round.from)} onchange={(typed) => now.set(`from:${round.id}`, typed)} />
					<DateLine hidesSame label="Último dia" before={round.to} value={now.value(`to:${round.id}`, round.to)} onchange={(typed) => now.set(`to:${round.id}`, typed)} />
					{#each round.items as item (item.id)}
						<DateLine hidesSame label="Prazo: {item.name}" kind="datetime-local" before={item.deadline} value={now.value(`deadline:${item.id}`, item.deadline)} onchange={(typed) => now.set(`deadline:${item.id}`, typed)} />
					{/each}
				{/each}
			</fieldset>
		{/each}
		<!-- Always the same height, so that a message does not push the button. -->
		<p class="error" role="alert">{error}</p>
		{#if mayChange}<button type="submit" class="button primary" disabled={isBusy}>{isBusy ? 'Conferindo…' : 'Ver o que isto muda'}</button>{/if}
	</form>

	{#if review !== null}
		{@const { effects, is_refused, mark } = review}
		<ConfirmDialog
			title={is_refused ? 'Assim não dá' : 'O que isto muda'}
			confirmLabel="Salvar"
			cancelLabel={is_refused ? 'Voltar e corrigir' : 'Cancelar'}
			errorLines={3}
			confirm={is_refused ? undefined : () => save(now, mark)}
			receipt="Salvo."
			onclose={closed}
		>
			{#if effects.length === 0}<p>Só as datas e os nomes. Ninguém é afetado.</p>{/if}
			<ul>
				{#each effects as effect, index (index)}
					<li class:refuses={effect.refuses}>{#if effect.where !== null}<strong>{effect.where}</strong>{/if}{effect.text}</li>
				{/each}
			</ul>
		</ConfirmDialog>
	{/if}
{/snippet}

<style>
	form {
		max-width: 760px;
	}
	.name {
		display: grid;
		gap: var(--space-1);
		margin: var(--space-2) 0;
	}
	fieldset {
		min-width: 0;
		margin: var(--space-6) 0 0;
		padding: var(--space-2) 0 0;
		border: 0;
		border-top: 1px solid var(--line-strong);
	}
	legend {
		float: left;
		width: 100%;
		padding: var(--space-3) 0 0;
		font: 600 20px/28px var(--font-data);
	}
	legend + * {
		clear: both;
	}
	h3 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 16px/24px var(--font-data);
	}
	.error {
		min-height: 48px;
		margin: var(--space-3) 0;
		color: var(--danger);
	}
	ul {
		display: grid;
		gap: var(--space-3);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li strong {
		display: block;
		font: 600 15px/22px var(--font-data);
	}
	.refuses {
		padding-left: var(--space-3);
		border-left: 4px solid var(--danger);
	}
</style>
