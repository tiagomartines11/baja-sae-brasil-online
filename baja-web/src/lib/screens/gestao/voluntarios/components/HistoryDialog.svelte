<!--
	HR corrects a line that we recorded, or takes it away because it did not
	happen. Only what HR changed is sent: the rest of the line stays as it is.
-->
<script lang="ts">
	import type { components } from '#lib/api/app-api.d.ts';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, historyLine, type ManagedProgram, type Registration } from '../words.ts';

	let {
		program,
		record,
		fact: given,
		ondone,
		onclose
	}: { program: ManagedProgram; record: Registration; fact: Registration['history'][number]; ondone: () => void; onclose: () => void } = $props();

	/** In the list of events: one that is not in it. */
	const OTHER = '-';
	// svelte-ignore state_referenced_locally (on purpose: what was on the screen when it opened)
	const [id, fact] = [record.id, given];
	const before = { event: fact.event_code ?? OTHER, text: fact.event_code === null ? (fact.event ?? '') : '', year: String(fact.year), activity: fact.activity_id, detail: fact.detail ?? '', day: fact.day ?? '', certainty: fact.certainty as string, result: (fact.result ?? '') as string };
	let now = $state({ ...before });
	let isAnnulling = $state(false);
	let reason = $state('');
	let options = $state.raw<components['schemas']['ManagedHistoryOptions'] | null>(null);
	let failure = $state('');

	$effect(() => {
		session.get<components['schemas']['ManagedHistoryOptions']>(`${API}/history-options?prog=${program.id}`).then(
			(answer) => (options = answer),
			(cause: unknown) => (failure = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.')
		);
	});
	// Until the lists arrive, each has what the line says today.
	const events = $derived(options?.events ?? []);
	const certainties = $derived(options?.certainties ?? [{ code: before.certainty, label: 'Carregando…' }]);
	const results = $derived(options?.results ?? (before.result === '' ? [] : [{ code: before.result, label: 'Carregando…' }]));
	const asksWhich = $derived(options?.activities.find(({ id: one }) => one === now.activity)?.asks_which ?? false);
	const isListed = $derived(events.some(({ code }) => code === before.event));

	function changes(): Record<string, unknown> {
		const change: Record<string, unknown> = {};
		if (now.event !== before.event || (now.event === OTHER && (now.text !== before.text || now.year !== before.year))) {
			Object.assign(change, now.event === OTHER ? { event: null, event_text: now.text, year: /^\d{4}$/.test(now.year) ? Number(now.year) : null } : { event: now.event });
		}
		if (now.activity !== before.activity) change.activity = now.activity;
		// Of another activity: also when the text is the same as before.
		if (asksWhich && (now.activity !== before.activity || now.detail !== before.detail)) change.details = { [now.activity]: now.detail };
		for (const field of ['day', 'certainty', 'result'] as const) if (now[field] !== before[field]) change[field] = now[field] === '' ? null : now[field];
		return change;
	}

	async function send() {
		const change = changes();
		if (!isAnnulling && Object.keys(change).length === 0) throw new ApiError('Mude algum campo, ou marque que não aconteceu.', 0, null);
		if (reason.trim() === '') throw new ApiError('Escreva o motivo, só para o RH.', 0, null);
		try {
			await session.send('POST', `${API}/registration/${isAnnulling ? 'annul' : 'correct'}-history?prog=${program.id}`, { id, fact: fact.id, reason, ...(isAnnulling ? {} : { change }) });
		} catch (cause) {
			if (cause instanceof ApiError && cause.code === 'out_of_date') ondone();
			throw cause;
		}
		ondone();
	}
</script>

<ConfirmDialog title="Corrigir o histórico" confirmLabel="Salvar" confirm={send} {onclose}>
	<p>Hoje está: <strong>{historyLine(fact)}</strong></p>
	{#if fact.mistake !== null}<p>A pessoa diz: “{fact.mistake.text}”</p>{/if}
	<fieldset disabled={isAnnulling}>
		<legend class="visually-hidden">O que é o certo</legend>
		<label>
			<span>Evento</span>
			<select class="input" bind:value={now.event}>
				{#if fact.event_code !== null && !isListed}<option value={fact.event_code}>{fact.event}</option>{/if}
				{#each events as { code, name } (code)}<option value={code}>{name}</option>{/each}
				{#if before.event === OTHER || options?.other_event}<option value={OTHER}>Outro evento</option>{/if}
			</select>
		</label>
		{#if now.event === OTHER}
			<div class="pair">
				<label><span>Nome do evento</span><input class="input" type="text" maxlength="100" bind:value={now.text} /></label>
				<label><span>Ano</span><input class="input" type="text" inputmode="numeric" maxlength="4" bind:value={now.year} /></label>
			</div>
		{/if}
		<label>
			<span>Atividade</span>
			<select class="input" bind:value={now.activity}>
				{#if !(options?.activities ?? []).some((one) => one.id === before.activity)}<option value={before.activity}>{fact.activity}</option>{/if}
				{#each options?.activities ?? [] as one (one.id)}<option value={one.id}>{'\u00a0\u00a0\u00a0'.repeat(one.level)}{one.name}</option>{/each}
			</select>
		</label>
		{#if asksWhich}<label><span>Qual?</span><input class="input" type="text" maxlength="100" autocomplete="off" bind:value={now.detail} /></label>{/if}
		<label>
			<span>Como sabemos</span>
			<select class="input" bind:value={now.certainty}>
				{#each certainties as { code, label } (code)}<option value={code}>{label}</option>{/each}
			</select>
		</label>
		<label>
			<span>O que aconteceu</span>
			<select class="input" bind:value={now.result}>
				<option value="">Não sabemos</option>
				{#each results as { code, label } (code)}<option value={code}>{label}</option>{/each}
			</select>
		</label>
		<label><span>Dia, se souber</span><input class="input" type="date" bind:value={now.day} /></label>
	</fieldset>
	<label class="choice"><input type="checkbox" bind:checked={isAnnulling} /> Isto não aconteceu: tirar do histórico</label>
	<label><span>Motivo: <strong>só o RH lê</strong></span><textarea class="input" rows="2" maxlength="500" bind:value={reason}></textarea></label>
	{#if failure !== ''}<p class="failure">{failure}</p>{/if}
</ConfirmDialog>

<style>
	fieldset {
		display: grid;
		gap: var(--space-3);
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	label:not(.choice) {
		display: grid;
		gap: var(--space-1);
		min-width: 0;
	}
	.pair {
		display: grid;
		gap: var(--space-3);
	}
	@media (min-width: 600px) {
		.pair {
			grid-template-columns: 1fr 1fr;
		}
	}
	.failure {
		color: var(--danger);
	}
</style>
