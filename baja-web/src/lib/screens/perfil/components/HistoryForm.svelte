<!-- One event somebody took part in: to add, or to correct one they added. -->
<script lang="ts">
	import type { components } from '#lib/api/app-api.d.ts';
	import { ApiError } from '#lib/api/client.ts';
	import { checkEventYear } from '#lib/validation/year.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import type { CardOf } from '../cards.ts';

	type Fact = CardOf<'history'>['data']['facts'][number];
	type Entry = components['schemas']['HistoryEntry'];

	let {
		fact,
		options,
		onsaved,
		oncancel
	}: {
		/** The one to correct, or null for a new one. */
		fact: Fact | null;
		/** Null while they are on their way. */
		options: components['schemas']['HistoryOptions'] | null;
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
	let errors = $state<Record<string, string>>({});
	let failure = $state('');
	let isSaving = $state(false);

	const isOther = $derived(event === OTHER);

	function check(): Record<string, string> {
		const wrong: Record<string, string> = {};
		if (event === '') wrong.event = 'Escolha o evento.';
		if (isOther && eventText.trim() === '') wrong.event_text = 'Escreva o nome do evento.';
		const yearError = isOther ? checkEventYear(year).error : null;
		if (yearError !== null) wrong.year = yearError;
		if (activity === null) wrong.activity = 'Escolha o que você fez.';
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
		errors = check();
		failure = '';
		if (Object.keys(errors).length > 0 || activity === null || isSaving) return;
		isSaving = true;
		const entry: Entry = {
			...(fact === null ? {} : { id: fact.id }),
			event: isOther ? null : event,
			event_text: isOther ? eventText.trim() : null,
			year: isOther ? Number(year) : null,
			activity
		};
		try {
			onsaved((await session.send<{ card: CardOf<'history'> }>(fact === null ? 'POST' : 'PUT', '/profile/history', entry)).card);
		} catch (cause) {
			if (cause instanceof ApiError && Object.keys(cause.fields).length > 0) errors = cause.fields;
			else failure = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
		} finally {
			isSaving = false;
		}
	}
</script>

{#snippet message(field: string)}<p id="history-{field}-message" class="message" role="status">{errors[field] ?? ''}</p>{/snippet}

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

	<label for="history-activity">O que você fez</label>
	<select id="history-activity" class="input" aria-describedby="history-activity-message" aria-invalid={'activity' in errors} bind:value={activity}>
		<option value={null} disabled>{options === null ? 'Carregando…' : 'Escolha'}</option>
		<!-- The spaces show what is part of what: a <select> has no other way. -->
		{#each options?.activities ?? [] as { id, name, level } (id)}<option value={id}>{'\u00a0\u00a0\u00a0'.repeat(level)}{name}</option>{/each}
	</select>
	{@render message('activity')}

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
	label {
		margin-bottom: var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	.message {
		/* Two lines, whatever it holds. */
		height: 44px;
		padding-top: var(--space-1);
		overflow: hidden;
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
