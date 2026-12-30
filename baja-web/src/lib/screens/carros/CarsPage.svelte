<!-- The cars of an event: the list, where each one is marked as present. -->
<script lang="ts">
	import { SvelteMap } from 'svelte/reactivity';
	import type { EventCar, EventCars } from '#lib/api/appClient.ts';
	import EventEnded from '#lib/components/EventEnded.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { Loaded } from '#lib/screens/equipes/loaded.svelte.ts';
	import LoadFailed from '#lib/screens/equipes/LoadFailed.svelte';
	import { teamAddress } from '#lib/screens/equipes/place.ts';
	import { search } from '#lib/screens/equipes/registry.ts';
	import RegistryTable from '#lib/screens/equipes/RegistryTable.svelte';
	import { Saving } from '#lib/screens/equipes/saving.svelte.ts';
	import { carForm, carSave, countText } from './cars.ts';
	import { addManyAddress, carAddress } from './place.ts';

	let { event }: { event: string } = $props();

	const page = new Loaded<EventCars>(() => `/cars?evt=${event}`);
	let typed = $state('');

	const teams = $derived(new Map(page.answer?.teams.map((team) => [team.id, team.name])));
	const teamOf = ({ team_id }: EventCar) => (team_id === null ? null : (teams.get(team_id) ?? null));
	const cars = $derived(page.answer?.cars ?? []);
	const textOf = (car: EventCar) => [car.number, car.name, car.school, car.city, car.state, teamOf(car)].join(' ');

	/** What was marked here since the page was opened. The rows are sorted by what it was, so none jumps from under a finger. */
	const marked = new SvelteMap<number, boolean>();
	/** Of each car changed here, its new version: the next change starts from it. */
	const versions = new SvelteMap<number, string | null>();
	const sending = new SvelteMap<number, boolean>();
	let failed = $state<string | null>(null);

	const isPresent = (car: EventCar) => marked.get(car.number) ?? car.present;
	const present = $derived(cars.filter(isPresent).length);

	const COLUMNS = [
		{ id: 'number', label: 'Carro', width: 90, numeric: true, value: ({ number }: EventCar) => number },
		// Before the name, to be in reach on a phone without sliding the table.
		{ id: 'present', label: 'Presente', width: 120, value: ({ present }: EventCar) => (present ? 0 : 1) },
		{ id: 'name', label: 'Nome', width: 230, value: ({ name }: EventCar) => name },
		{ id: 'school', label: 'Escola', width: 300, value: ({ school }: EventCar) => school },
		{ id: 'state', label: 'Estado', width: 100, value: ({ state }: EventCar) => state },
		{ id: 'team', label: 'Equipe permanente', width: 210, value: teamOf }
	];

	async function mark(car: EventCar, box: HTMLInputElement) {
		const now = box.checked;
		const saving = new Saving(versions.get(car.number) ?? car.version);
		sending.set(car.number, true);
		failed = null;
		const done = await saving.send('PUT', `/car?evt=${event}&car=${car.number}`, { ...carSave({ ...carForm(car), present: now }) });
		sending.delete(car.number);
		if (done === null) {
			// Back to what is stored, as far as this page knows.
			box.checked = !now;
			failed = `Carro ${car.number}: ${saving.said?.text ?? 'nada foi salvo.'}${saving.differences.length > 0 ? ' Abra o carro para ver o que mudou.' : ''}`;
			return;
		}
		versions.set(car.number, saving.version);
		marked.set(car.number, now);
	}
</script>

{#if page.error !== null && page.answer === null}
	<LoadFailed title="Carros do evento" error={page.error} refused="Você não cuida dos carros deste evento" help="Se deveria, fale com quem organiza o evento." onretry={() => page.again()} />
{:else}
	<h1>Carros do evento</h1>
	<p class="event">{page.answer === null ? '' : `${page.answer.event.title} (${event})`} <TestMark event={page.answer?.event} /></p>
	<div class="tools">
		<input type="search" aria-label="Buscar" placeholder="Buscar número, nome ou escola" bind:value={typed} autocomplete="off" />
		<!-- Until the answer says that the event goes on, they would only come and go. -->
		{#if page.answer !== null && !page.answer.event.finished}
			<a class="button" href={carAddress(event, 'new')}>Novo carro</a>
			<a class="button" href={addManyAddress(event)}>Adicionar vários</a>
		{/if}
	</div>
	{#if page.answer === null}
		<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 400px"></span></div>
	{:else}
		{#if page.answer.event.finished}<EventEnded>Só a equipe permanente ainda pode mudar: abra o carro.</EventEnded>{/if}
		<p class="count">{countText(cars.length, 'carro', 'carros')}, {countText(present, 'presente', 'presentes')}</p>
		<p class="failed" role="alert">{failed ?? ''}</p>
		<RegistryTable label="Carros" columns={COLUMNS} rows={search(cars, typed, textOf)} keyOf={(car) => car.number} empty={cars.length === 0 ? 'Este evento ainda não tem carros.' : 'Nada com este nome.'}>
			{#snippet cell(car, column)}
				{#if column === 'number'}
					{car.number}
				{:else if column === 'name'}
					<a href={carAddress(event, car.number)}>{car.name ?? '(sem nome)'}</a>{#if car.disqualified}<small class="out">desclassificado</small>{/if}
				{:else if column === 'school'}
					{car.school ?? '–'}
				{:else if column === 'state'}
					{car.state ?? '–'}
				{:else if column === 'team'}
					{@const team = teamOf(car)}
					{#if team === null || car.team_id === null}
						<small>sem equipe</small>
					{:else if page.answer?.can_create_teams}
						<a href={teamAddress(page.answer.program.id, car.team_id)}>{team}</a>
					{:else}
						{team}
					{/if}
				{:else if page.answer?.event.finished}
					{car.present ? 'Sim' : 'Não'}
				{:else}
					<label><input type="checkbox" checked={isPresent(car)} disabled={sending.has(car.number)} aria-label="Carro {car.number} presente" onchange={(change) => mark(car, change.currentTarget)} /></label>
				{/if}
			{/snippet}
		</RegistryTable>
	{/if}
{/if}

<style>
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	.event {
		min-height: 24px;
		color: var(--ink-muted);
	}
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-4) 0 var(--space-3);
	}
	.tools input {
		flex: 1 1 240px;
		min-width: 0;
		height: var(--size-touch);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	.count {
		font: 600 16px/24px var(--font-data);
	}
	/* Its room is always there, so what it says moves no row. */
	.failed {
		min-height: 48px;
		color: var(--danger);
		font: 600 15px/24px var(--font-data);
	}
	small.out {
		color: var(--danger);
	}
	label {
		display: flex;
		align-items: center;
		width: 100%;
		min-height: 44px;
		cursor: pointer;
	}
	label input {
		width: 24px;
		height: 24px;
		accent-color: var(--action);
	}
</style>
