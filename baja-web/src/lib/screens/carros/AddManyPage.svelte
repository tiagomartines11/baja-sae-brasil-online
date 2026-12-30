<!--
	Adding many cars at once, from those of another event. The person sees each
	one with its number and what is in the way, and then all are added or none.
-->
<script lang="ts">
	import type { EventCars, FilledCar } from '#lib/api/appClient.ts';
	import TestMark from '#lib/components/TestMark.svelte';
	import EventEnded from '#lib/components/EventEnded.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import FormField from '#lib/screens/equipes/FormField.svelte';
	import { Loaded } from '#lib/screens/equipes/loaded.svelte.ts';
	import LoadFailed from '#lib/screens/equipes/LoadFailed.svelte';
	import RegistryTable from '#lib/screens/equipes/RegistryTable.svelte';
	import { Saving } from '#lib/screens/equipes/saving.svelte.ts';
	import { ApiError } from '#lib/api/client.ts';
	import { askBeforeLosing } from '#lib/screens/configurar/unsaved.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { carsToAdd, countText, HIGHEST_NUMBER, numberProblems, problemsByRow, rowsToRepeat, type Row } from './cars.ts';
	import { carsAddress } from './place.ts';

	let { event }: { event: string } = $props();

	const page = new Loaded<EventCars>(() => `/cars?evt=${event}`);
	const saving = new Saving();
	const id = $props.id();

	let from = $state('');
	let rows = $state<Row[]>([]);
	let isLoading = $state(false);
	let failed = $state<string | null>(null);
	/** How many were added, when it is done. */
	let added = $state<number | null>(null);
	/** Of the last attempt, until something is changed. */
	let refused = $state.raw(new Map<number, string>());

	const here = $derived(page.answer?.cars ?? []);
	const teams = $derived(new Map(page.answer?.teams.map((team) => [team.id, team.name])));
	const chosen = $derived(rows.filter(({ isChosen }) => isChosen).length);
	const problems = $derived(new Map([...refused, ...numberProblems(rows, here)]));

	const toCorrect = $derived(rows.filter(({ id: row }) => problems.has(row)).map(({ car }) => car.name));

	askBeforeLosing(() => added === null && rows.length > 0);

	const COLUMNS = [
		{ id: 'chosen', label: 'Adicionar', width: 60 },
		{ id: 'number', label: 'Número', width: 110, numeric: true, value: ({ car }: Row) => car.number },
		// With what is in the way under it: on a phone a column of its own would be out of sight.
		{ id: 'name', label: 'Nome', width: 300, value: ({ car }: Row) => car.name },
		{ id: 'school', label: 'Escola', width: 280, value: ({ car }: Row) => car.school }
	];

	let asked = 0;
	async function load() {
		const mine = ++asked;
		rows = [];
		refused = new Map();
		failed = null;
		saving.said = null;
		if (from === '') return;
		isLoading = true;
		try {
			const answer = await session.get<{ cars: FilledCar[] }>(`/cars/repeat?evt=${event}&from=${from}`);
			if (mine === asked) rows = rowsToRepeat(answer.cars, here);
		} catch (cause) {
			if (mine === asked) failed = cause instanceof ApiError ? cause.message : 'Não foi possível abrir os carros.';
		} finally {
			if (mine === asked) isLoading = false;
		}
	}

	function chooseAll(isChosen: boolean) {
		for (const row of rows) row.isChosen = isChosen;
		refused = new Map();
	}

	async function save(submit: SubmitEvent) {
		submit.preventDefault();
		const cars = carsToAdd(rows);
		if ((await saving.send('POST', `/cars?evt=${event}`, { cars })) === null) {
			refused = problemsByRow(saving.wrong, rows);
			// Somebody may have added cars since: the numbers they took are shown.
			page.again();
			return;
		}
		added = cars.length;
	}
</script>

<p><a href={carsAddress(event)}>← Carros do evento</a></p>
{#if page.error !== null && page.answer === null}
	<LoadFailed title="Adicionar vários carros" error={page.error} refused="Você não cuida dos carros deste evento" help="Se deveria, fale com quem organiza o evento." onretry={() => page.again()} />
{:else}
	<h1>Adicionar vários carros</h1>
	<TestMark event={page.answer?.event} />
	{#if page.answer === null}
		<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 400px"></span></div>
	{:else if added !== null}
		<Notice kind="info" title={added === 1 ? '1 carro adicionado' : `${added} carros adicionados`}><a href={carsAddress(event)}>Ver os carros do evento</a></Notice>
	{:else if page.answer.event.finished}
		<EventEnded />
	{:else if page.answer.sources.length === 0}
		<Notice kind="warn" title="Nenhum outro evento deste programa tem carros">Adicione os carros um a um.</Notice>
	{:else}
		<p>Escolha um evento anterior. Os carros dele entram em {event} com os mesmos nomes, e você decide quais e com que número.</p>
		<form onsubmit={save} aria-label="Vários carros">
			<div class="source">
				<FormField id="{id}-from" label="Evento anterior">
					<select id="{id}-from" bind:value={from} onchange={load}>
						<option value="">Escolha</option>
						{#each page.answer.sources as source (source.id)}<option value={source.id}>{source.id} – {source.title} ({countText(source.cars, 'carro', 'carros')})</option>{/each}
					</select>
				</FormField>
			</div>
			{#if failed !== null}<Notice kind="danger" title="Não foi possível abrir os carros">{failed}</Notice>{/if}
			{#if isLoading}
				<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 400px"></span></div>
			{:else if rows.length > 0}
				<div class="all">
					<button type="button" class="button" onclick={() => chooseAll(true)}>Marcar todos</button>
					<button type="button" class="button" onclick={() => chooseAll(false)}>Desmarcar todos</button>
				</div>
				<RegistryTable label="Carros para adicionar" columns={COLUMNS} {rows} keyOf={(row) => row.id} empty="">
					{#snippet cell(row, column)}
						{#if column === 'chosen'}
							<label><input type="checkbox" bind:checked={row.isChosen} onchange={() => (refused = new Map())} aria-label="Adicionar {row.car.name}" /></label>
						{:else if column === 'number'}
							<input class="number" class:wrong={problems.has(row.id)} type="number" min="1" max={HIGHEST_NUMBER} bind:value={row.number} oninput={() => (refused = new Map())} disabled={!row.isChosen} aria-label="Número de {row.car.name}" aria-describedby="{id}-{row.id}" />
						{:else if column === 'name'}
							{row.car.name}
							<small id="{id}-{row.id}" class="about" class:problem={problems.has(row.id)}>{problems.get(row.id) ?? (row.note || (row.car.team_id === null ? 'sem equipe' : teams.get(row.car.team_id)))}</small>
						{:else}
							{row.car.school ?? '–'}
						{/if}
					{/snippet}
				</RegistryTable>
				<p class="ready" role="status">
					{#if problems.size > 0}<span class="problem">Falta corrigir: {toCorrect.slice(0, 5).join(', ')}{toCorrect.length > 5 ? ` e mais ${toCorrect.length - 5}` : ''}.</span>{:else}{saving.said?.text ?? ''}{/if}
				</p>
				<button type="submit" class="button primary" disabled={saving.isSending || chosen === 0 || problems.size > 0}>Adicionar {countText(chosen, 'carro', 'carros')}</button>
			{/if}
		</form>
	{/if}
{/if}

<style>
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	p > a {
		color: var(--link);
	}
	.source {
		max-width: var(--size-prose);
	}
	.all {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-3) 0;
	}
	label {
		display: flex;
		align-items: center;
		min-height: 44px;
		cursor: pointer;
	}
	label input {
		width: 24px;
		height: 24px;
		accent-color: var(--action);
	}
	.number {
		width: 100%;
		height: 44px;
		padding: 0 var(--space-2);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 600 17px/24px var(--font-data);
		text-align: right;
	}
	.number.wrong {
		border-color: var(--danger);
	}
	.number:disabled {
		opacity: 0.5;
	}
	/* Room for two lines, so what it says while a number is typed moves no row. */
	small.about {
		min-height: 40px;
		line-height: 20px;
	}
	.problem,
	small.problem {
		color: var(--danger);
		font-weight: 600;
	}
	.ready {
		min-height: 48px;
		padding: var(--space-3) 0;
	}
</style>
