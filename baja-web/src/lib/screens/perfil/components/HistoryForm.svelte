<!--
	What somebody did at an event. A new one: the event once, and everything
	they did there ticked at once. Correcting one they added is about that one.
-->
<script lang="ts">
	import type { components } from '#lib/api/app-api.d.ts';
	import { ApiError } from '#lib/api/client.ts';
	import { checkEventYear } from '#lib/validation/year.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import type { CardOf } from '../cards.ts';
	import type { Fact } from '../history.ts';

	type Schemas = components['schemas'];

	let {
		fact,
		facts,
		options,
		onsaved,
		oncancel
	}: {
		/** The one to correct, or null for a new event. */
		fact: Fact | null;
		/** What is in the history already: at the same event, it cannot be ticked again. */
		facts: Fact[];
		/** Null while they are on their way. */
		options: Schemas['HistoryOptions'] | null;
		onsaved: (card: CardOf<'history'>) => void;
		oncancel: () => void;
	} = $props();

	/** In the list of events: one that is not in it. */
	const OTHER = '-';
	// What the fields hold is the person's from here on.
	// svelte-ignore state_referenced_locally
	const start = fact;
	let event = $state(start === null ? '' : (start.event_code ?? OTHER));
	let eventText = $state(start !== null && start.event_code === null ? start.event : '');
	let year = $state(start?.year?.toString() ?? '');
	let activity = $state<number | null>(start?.activity_id ?? null);
	let ticked = $state<number[]>([]);
	/** What it was, for the activities that ask for it. */
	let details = $state<Record<number, string>>(start === null || start.detail === null ? {} : { [start.activity_id]: start.detail });
	let errors = $state<Record<string, string>>({});
	let failure = $state('');
	let isSaving = $state(false);

	const isOther = $derived(event === OTHER);
	const already = $derived(facts.filter(({ event_code }) => event_code !== null && event_code === event).map(({ activity_id }) => activity_id));
	const toAdd = $derived(ticked.filter((id) => !already.includes(id)));

	const asking = $derived((options?.activities ?? []).filter(({ id, asks_which }) => asks_which && (fact === null ? toAdd.includes(id) : activity === id)).map(({ id }) => id));
	const detailsToSend = $derived(Object.fromEntries(asking.map((id) => [id, (details[id] ?? '').trim()])));

	function check(): Record<string, string> {
		const wrong: Record<string, string> = {};
		if (event === '') wrong.event = 'Escolha o evento.';
		if (isOther && eventText.trim() === '') wrong.event_text = 'Escreva o nome do evento.';
		const yearError = isOther ? checkEventYear(year).error : null;
		if (yearError !== null) wrong.year = yearError;
		if (fact !== null && activity === null) wrong.activity = 'Escolha o que você fez.';
		if (fact === null && toAdd.length === 0) wrong.activities = 'Marque pelo menos uma atividade.';
		for (const id of asking) if (detailsToSend[id] === '') wrong[`detail_${id}`] = 'Escreva qual foi a atividade.';
		return wrong;
	}

	/** Said as soon as they are done with it, like the other fields of the profile. */
	function leaveYear() {
		const error = year.trim() === '' ? null : checkEventYear(year).error;
		if (error === null) delete errors.year;
		else errors.year = error;
	}

	async function save(submitted: SubmitEvent) {
		submitted.preventDefault();
		if (isSaving) return;
		errors = check();
		failure = '';
		if (Object.keys(errors).length > 0) return;
		isSaving = true;
		const where = { event: isOther ? null : event, event_text: isOther ? eventText.trim() : null, year: isOther ? Number(year) : null };
		try {
			const answer = await (fact === null
				? session.send<{ card: CardOf<'history'> }>('POST', '/profile/history', { ...where, activities: toAdd, details: detailsToSend } satisfies Schemas['HistoryAddition'])
				: session.send<{ card: CardOf<'history'> }>('PUT', '/profile/history', { ...where, id: fact.id, activity, details: detailsToSend } satisfies Schemas['HistoryEntry']));
			onsaved(answer.card);
		} catch (cause) {
			if (cause instanceof ApiError && Object.keys(cause.fields).length > 0) errors = cause.fields;
			else failure = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
		} finally {
			isSaving = false;
		}
	}
</script>

{#snippet message(field: string)}<p id="history-{field}-message" class="message" role="status">{errors[field] ?? ''}</p>{/snippet}

{#snippet which(id: number)}
	<div class="which">
		<label for="history-detail-{id}">Qual?</label>
		<input id="history-detail-{id}" class="input" type="text" maxlength="100" autocomplete="off" aria-describedby="history-detail_{id}-message" aria-invalid={`detail_${id}` in errors} bind:value={details[id]} />
		{@render message(`detail_${id}`)}
	</div>
{/snippet}

<form novalidate onsubmit={save}>
	<label for="history-event">Evento</label>
	<select id="history-event" class="input" aria-describedby="history-event-message" aria-invalid={'event' in errors} bind:value={event}>
		<option value="" disabled>{options === null ? 'Carregando…' : 'Escolha'}</option>
		{#each options?.events ?? [] as { code, name } (code)}<option value={code}>{name}</option>{/each}
		<option value={OTHER}>Outro evento</option>
	</select>
	{@render message('event')}

	{#if isOther}
		<label for="history-event_text">Nome do evento</label>
		<input id="history-event_text" class="input" type="text" maxlength="100" aria-describedby="history-event_text-message" aria-invalid={'event_text' in errors} bind:value={eventText} />
		{@render message('event_text')}
		<label for="history-year">Ano</label>
		<input id="history-year" class="input" type="text" inputmode="numeric" maxlength="4" aria-describedby="history-year-message" aria-invalid={'year' in errors} bind:value={year} onblur={leaveYear} />
		{@render message('year')}
	{/if}

	{#if fact === null}
		<!-- Above the list, and not below: the list is long, and the message has to be seen. -->
		<fieldset aria-describedby="history-activities-message">
			<legend>Marque tudo o que você fez neste evento</legend>
			{@render message('activities')}
			{#each options?.activities ?? [] as { id, name, level } (id)}
				{@const isThere = already.includes(id)}
				<label class="choice" style:margin-left="{level * 20}px">
					{#if isThere}<input type="checkbox" checked disabled />{:else}<input type="checkbox" value={id} bind:group={ticked} />{/if}
					<span>{name}{#if isThere}<small>Já está no seu histórico</small>{/if}</span>
				</label>
				{#if asking.includes(id)}{@render which(id)}{/if}
			{:else}
				<p>Carregando…</p>
			{/each}
		</fieldset>
	{:else}
		<label for="history-activity">O que você fez</label>
		<select id="history-activity" class="input" aria-describedby="history-activity-message" aria-invalid={'activity' in errors} bind:value={activity}>
			<option value={null} disabled>{options === null ? 'Carregando…' : 'Escolha'}</option>
			<!-- The spaces show what is part of what: a <select> has no other way. -->
			{#each options?.activities ?? [] as { id, name, level } (id)}<option value={id}>{'\u00a0\u00a0\u00a0'.repeat(level)}{name}</option>{/each}
		</select>
		{@render message('activity')}
		{#if activity !== null && asking.includes(activity)}{@render which(activity)}{/if}
	{/if}

	<p class="message" role="alert">{failure}</p>
	<div class="actions">
		<button type="submit" class="button primary" disabled={isSaving}>Salvar</button>
		<button type="button" class="button quiet" disabled={isSaving} onclick={oncancel}>Cancelar</button>
	</div>
</form>

<style>
	form {
		display: grid;
		margin-top: var(--space-3);
	}
	label:not(.choice),
	legend {
		margin-bottom: var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	legend {
		padding: 0;
	}
	fieldset {
		display: grid;
		gap: var(--space-1);
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	.which {
		display: grid;
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	.message {
		/* Two lines, whatever it holds. */
		min-height: 44px;
		padding-top: var(--space-1);
		color: var(--danger);
		font-size: 15px;
		line-height: 20px;
	}
	.actions {
		display: grid;
		gap: var(--space-2);
	}
	@media (min-width: 600px) {
		.actions {
			display: flex;
		}
	}
</style>
