<!--
	Cars, with a button to choose the team of each: the ones without a team, or
	the ones of one team. A car that gets another team keeps its row and says
	where it went: the list only changes when the page is opened again.
-->
<script lang="ts">
	import { SvelteMap } from 'svelte/reactivity';
	import type { TeamCar } from '#lib/api/appClient.ts';
	import { teamAddress } from './place.ts';
	import { carKey, type TeamRow } from './registry.ts';
	import RegistryTable from './RegistryTable.svelte';
	import { Saving } from './saving.svelte.ts';
	import TeamPicker from './TeamPicker.svelte';

	let {
		program,
		cars,
		teams,
		team,
		empty,
		onchange
	}: {
		program: string;
		cars: TeamCar[];
		teams: TeamRow[];
		/** Whose cars these are; null for cars without a team. */
		team: number | null;
		empty: string;
		onchange?: () => void;
	} = $props();

	const COLUMNS = [
		{ id: 'event', label: 'Evento', width: 190, value: ({ event }: TeamCar) => `${event.year ?? ''} ${event.id}` },
		{ id: 'car', label: 'Carro', width: 90, numeric: true, value: ({ car }: TeamCar) => car },
		{ id: 'name', label: 'Nome no evento', width: 230, value: ({ name }: TeamCar) => name },
		{ id: 'school', label: 'Escola no evento', width: 290, value: ({ school }: TeamCar) => school },
		{ id: 'team', label: 'Equipe', width: 260 }
	];

	let choosing = $state.raw<TeamCar | null>(null);
	/** What was chosen here: car => its new team, or null for none. */
	const chosen = new SvelteMap<string, TeamRow | null>();
	let saving = $state.raw(new Saving());

	const teamNow = (car: TeamCar) => {
		const changed = chosen.get(carKey(car));
		return changed === undefined ? team : (changed?.id ?? null);
	};

	function open(car: TeamCar) {
		saving = new Saving();
		choosing = car;
	}

	async function choose(car: TeamCar, next: TeamRow | null) {
		const done = await saving.send('POST', `/team/car?prog=${program}`, { event: car.event.id, car: car.car, seen: teamNow(car), team: next?.id ?? null });
		if (done === null) return;
		chosen.set(carKey(car), next);
		choosing = null;
		onchange?.();
	}
</script>

<RegistryTable label="Carros" columns={COLUMNS} rows={cars} keyOf={carKey} {empty}>
	{#snippet cell(car, column)}
		{#if column === 'event'}
			{car.event.id}<small>{car.event.title}</small>
		{:else if column === 'car'}
			{car.car}
		{:else if column === 'name'}
			{car.name}
		{:else if column === 'school'}
			{car.school}
		{:else}
			{@const changed = chosen.get(carKey(car))}
			<!-- The button first, and at most two lines beside it: what was chosen moves neither the button nor the rows. -->
			<div class="team">
				<button type="button" class="choose" aria-label="Escolher a equipe do carro {car.car} de {car.event.id}" onclick={() => open(car)}>
					{teamNow(car) === null ? 'Escolher' : 'Mudar'}
				</button>
				{#if changed}<a href={teamAddress(program, changed.id)} title={changed.name}>{changed.name}</a>{:else if changed === null}<small>sem equipe</small>{/if}
			</div>
		{/if}
	{/snippet}
</RegistryTable>

{#if choosing !== null}
	{@const car = choosing}
	<TeamPicker title="Carro {car.car} de {car.event.id}" {car} {teams} current={teamNow(car)} {saving} onchoose={(next) => choose(car, next)} onclose={() => (choosing = null)} />
{/if}

<style>
	.team {
		display: flex;
		align-items: center;
		gap: var(--space-3);
	}
	.team a {
		display: -webkit-box;
		overflow: hidden;
		-webkit-box-orient: vertical;
		-webkit-line-clamp: 2;
		line-clamp: 2;
	}
	.choose {
		flex: none;
		width: 72px;
		min-height: 40px;
		padding: 0;
		border: 0;
		background: none;
		color: var(--link);
		font: 600 16px/22px var(--font-data);
		text-align: left;
		text-decoration: underline;
		cursor: pointer;
	}
</style>
