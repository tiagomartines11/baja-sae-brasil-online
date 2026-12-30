<!-- One more car in the event: choosing the team fills in the rest, from its last event. -->
<script lang="ts">
	import { goto } from '$app/navigation';
	import type { EventCars } from '#lib/api/appClient.ts';
	import EventEnded from '#lib/components/EventEnded.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { askBeforeLosing } from '#lib/screens/configurar/unsaved.ts';
	import FormField from '#lib/screens/equipes/FormField.svelte';
	import type { Loaded } from '#lib/screens/equipes/loaded.svelte.ts';
	import SaveBar from '#lib/screens/equipes/SaveBar.svelte';
	import { Saving } from '#lib/screens/equipes/saving.svelte.ts';
	import CarFields from './CarFields.svelte';
	import { carForm, EMPTY, HIGHEST_NUMBER, newCar, refilled, startOf } from './cars.ts';
	import { carsAddress } from './place.ts';
	import TeamChooser from './TeamChooser.svelte';

	let { event, page, list }: { event: string; page: EventCars; list: Loaded<EventCars> } = $props();

	let form = $state(carForm(EMPTY));
	/** What the last choice of a team filled in. */
	let start = $state.raw<Parameters<typeof carForm>[0]>(EMPTY);
	const saving = new Saving();
	const id = $props.id();

	const names = $derived(new Map(page.cars.map(({ number, name }) => [number, name])));
	const wrong = $derived(Object.fromEntries(Object.entries(saving.wrong).map(([field, message]) => [field.replace(/^0\./, ''), message])));
	const taken = $derived(form.number !== null && names.has(form.number) ? `Já é de ${names.get(form.number) ?? 'outro carro'}. Escolha outro.` : undefined);

	let isSaved = false;
	askBeforeLosing(() => !isSaved && JSON.stringify(form) !== JSON.stringify(carForm(EMPTY)));

	/** Set after a team is created: chosen as soon as the list has it. */
	let created = $state<number | null>(null);
	$effect(() => {
		if (created !== null && page.teams.some(({ id: team }) => team === created)) {
			choose(created);
			created = null;
		}
	});

	function choose(id: number | null) {
		const team = page.teams.find((one) => one.id === id);
		const next = team === undefined ? EMPTY : startOf(team, new Set(names.keys()));
		form = refilled(form, start, next);
		start = next;
	}

	async function save(submit: SubmitEvent) {
		submit.preventDefault();
		if ((await saving.send('POST', `/cars?evt=${event}`, { cars: [newCar(form)] })) === null) return;
		isSaved = true;
		await goto(carsAddress(event));
	}
</script>

<h1>Novo carro</h1>
<TestMark event={page.event} />
{#if page.event.finished}
	<EventEnded />
{:else}
	<form onsubmit={save} aria-label="Carro">
		<TeamChooser
			{page}
			{form}
			title="Equipe do carro novo"
			wrong={wrong.team_id}
			onchoose={choose}
			oncreate={(team) => {
				created = team;
				list.again();
			}}
		/>
		<p class="from">{start.team_id !== null && 'event' in start && start.event ? `Preenchido com o carro da equipe em ${start.event}. Confira e mude o que precisar.` : ''}</p>
		<FormField id="{id}-number" label="Número" help="De 1 a {HIGHEST_NUMBER}. Não muda depois." wrong={taken ?? wrong.number}>
			<input id="{id}-number" type="number" bind:value={form.number} min="1" max={HIGHEST_NUMBER} aria-describedby="{id}-number-about" />
		</FormField>
		<CarFields bind:form storedState={null} {wrong} />
		<label class="check"><input type="checkbox" bind:checked={form.present} /> Presente</label>
		<SaveBar {saving} canSave={taken === undefined} />
	</form>
{/if}

<style>
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	form {
		max-width: var(--size-prose);
	}
	.from {
		min-height: 24px;
		margin-top: var(--space-2);
		color: var(--ink-muted);
		font: 500 15px/24px var(--font-data);
	}
	.check {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: var(--size-touch);
		font: 600 16px/24px var(--font-data);
	}
	.check input {
		width: 22px;
		height: 22px;
		accent-color: var(--action);
	}
</style>
