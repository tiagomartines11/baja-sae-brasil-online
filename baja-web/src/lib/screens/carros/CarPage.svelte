<!--
	One car of the event: its data, its team, deleting it, and its history.
	After the event ends only the team can still be changed.
-->
<script lang="ts">
	import { goto } from '$app/navigation';
	import type { EventCarPage, EventCars } from '#lib/api/appClient.ts';
	import EventEnded from '#lib/components/EventEnded.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { askBeforeLosing } from '#lib/screens/configurar/unsaved.ts';
	import type { Loaded } from '#lib/screens/equipes/loaded.svelte.ts';
	import { FIELD_NAMES, storedText, timeText } from '#lib/screens/equipes/registry.ts';
	import SaveBar from '#lib/screens/equipes/SaveBar.svelte';
	import { Saving } from '#lib/screens/equipes/saving.svelte.ts';
	import CarFields from './CarFields.svelte';
	import { carActionText, carForm, carSave } from './cars.ts';
	import { carsAddress } from './place.ts';
	import TeamChooser from './TeamChooser.svelte';

	let {
		event,
		page,
		list,
		opened,
		onchange
	}: {
		event: string;
		page: EventCars;
		list: Loaded<EventCars>;
		opened: EventCarPage;
		/** Something was saved: load the car again. */
		onchange: () => void;
	} = $props();

	// The form starts with the car as it was opened, and is the person's from then on.
	// svelte-ignore state_referenced_locally
	let form = $state(carForm(opened.car));
	// svelte-ignore state_referenced_locally
	const saving = new Saving(opened.car.version);
	let asksToDelete = $state(false);

	/** The form as it was opened or last saved. */
	// svelte-ignore state_referenced_locally
	let saved = $state.raw(JSON.stringify(form));
	askBeforeLosing(() => JSON.stringify(form) !== saved);

	const isLocked = $derived(page.event.finished);
	const address = $derived(`/car?evt=${event}&car=${opened.car.number}`);

	async function save(submit?: SubmitEvent) {
		submit?.preventDefault();
		const sent = JSON.stringify(form);
		if ((await saving.send('PUT', address, { ...carSave(form) })) === null) return;
		saved = sent;
		onchange();
		saving.said = { kind: 'info', text: 'Carro salvo.' };
	}

	async function remove() {
		if ((await saving.send('DELETE', address, {})) !== null) {
			saved = JSON.stringify(form);
			await goto(carsAddress(event), { replaceState: true });
		}
		asksToDelete = false;
	}
</script>

<h1>Carro {opened.car.number}</h1>
<p class="event">{page.event.title} ({event}) <TestMark event={page.event} /></p>
{#if isLocked}<EventEnded>Só a equipe permanente do carro ainda pode mudar.</EventEnded>{/if}
<form onsubmit={save} aria-label="Carro">
	<label class="check"><input type="checkbox" bind:checked={form.present} disabled={isLocked} /> Presente</label>
	<label class="check"><input type="checkbox" bind:checked={form.disqualified} disabled={isLocked} /> Desclassificado</label>
	{#if !isLocked}<p class="help">Desclassificado, ele sai da classificação. Os pontos dos outros carros só mudam quando a prova for calculada de novo.</p>{/if}
	<CarFields bind:form {isLocked} storedState={opened.car.state} wrong={saving.wrong} />
	<TeamChooser
		{page}
		{form}
		title="Equipe do carro {opened.car.number}"
		wrong={saving.wrong.team_id}
		onchoose={(team) => (form.team_id = team)}
		oncreate={(team) => {
			form.team_id = team;
			list.again();
		}}
	/>
	<p class="help">Mudar a equipe não muda o nome nem a escola do carro neste evento.</p>
	<SaveBar {saving}>
		{#if opened.kept_by.length === 0 && !isLocked}
			{#if asksToDelete}
				<button type="button" class="button" disabled={saving.isSending} onclick={remove}>Apagar mesmo</button>
			{:else}
				<button type="button" class="button quiet" onclick={() => (asksToDelete = true)}>Apagar o carro</button>
			{/if}
		{/if}
	</SaveBar>
</form>

{#if opened.kept_by.length > 0 && !isLocked}
	<section aria-label="Apagar o carro">
		<h2>Este carro não pode ser apagado</h2>
		<p>Ele tem neste evento:</p>
		<ul>
			{#each opened.kept_by as one (one)}<li>{one}</li>{/each}
		</ul>
		<p>Se ele não veio, marque como ausente. As notas ficam guardadas.</p>
		{#if form.present}
			<button
				type="button"
				class="button"
				disabled={saving.isSending}
				onclick={() => {
					form.present = false;
					void save();
				}}>Marcar ausente</button
			>
		{/if}
	</section>
{/if}

<section aria-label="Histórico">
	<h2>Histórico</h2>
	{#if opened.history.length === 0}<p class="help">Nada mudou desde que há histórico.</p>{/if}
	<ul class="history">
		{#each opened.history as line (line.id)}
			<li>
				<span>{timeText(line.at)}</span> <strong>{line.username}</strong> {carActionText(line)}
				{#if line.reason !== null}<p>Motivo: {line.reason}</p>{/if}
				{#each line.changes as { field, before, after } (field)}
					<p>{FIELD_NAMES[field]}: {storedText(field, before, [])} → {storedText(field, after, [])}</p>
				{/each}
			</li>
		{/each}
	</ul>
</section>

<style>
	h1 {
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
	form,
	section {
		max-width: var(--size-prose);
	}
	.event,
	.help {
		color: var(--ink-muted);
	}
	.help {
		font: 500 14px/20px var(--font-data);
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
	section .button {
		margin-top: var(--space-3);
	}
	.history {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.history li {
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	.history span,
	.history p {
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
