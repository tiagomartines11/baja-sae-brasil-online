<!--
	"Dia": one day, each place with its people. HR uses this standing, on a phone,
	with a bad signal. Touch somebody, then a place: nothing is dragged, and nothing
	is saved before "Confira antes de salvar" (ChangeDialog.svelte).

	Another day or a search asks the server for nothing: everything is in one answer.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import { MediaQuery } from 'svelte/reactivity';
	import { allocationAddress, dayOf, firstName, isCalled, whichDay, type AllocatedPerson } from './allocation.ts';
	import { ChosenDay } from './chosenDay.svelte.ts';
	import DayButtons from './components/DayButtons.svelte';
	import DayPlaces from './components/DayPlaces.svelte';
	import PersonLine from './components/PersonLine.svelte';
	import WithMap, { type Actions } from './components/WithMap.svelte';
	import { dayLineOf, dayTotal, freeOn, type AllocationMap } from './map.ts';
	import type { RoundHead } from './rounds.ts';
	import type { ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	// svelte-ignore state_referenced_locally (another round draws the page anew)
	const chosen = new ChosenDay(allocationAddress(program.id, round.id, 'dia'));
	let text = $state('');
	let onlyProblems = $state(false);
	/** Who HR touched, and did not put down yet. */
	let picked = $state.raw<AllocatedPerson | null>(null);
	let bar = $state<HTMLElement>();
	const isPhone = new MediaQuery('max-width: 899px');
	/** The list of who is free: beside the places on a computer, above them and closed on a phone. */
	let isFreeOpen = $state(!isPhone.current);

	/** @param isLeaving the list they were in closes now, so the keyboard goes on from the bar */
	async function pick(person: AllocatedPerson, isLeaving: boolean) {
		if (picked?.id === person.id) return drop();
		picked = person;
		if (!isLeaving) return;
		text = '';
		if (isPhone.current) isFreeOpen = false;
		await tick();
		bar?.focus({ preventScroll: true });
	}
	function drop() {
		picked = null;
	}
	function onkeydown(event: KeyboardEvent) {
		// In a window, Esc closes that window and nothing else.
		if (event.key === 'Escape' && document.querySelector('dialog[open]') === null) drop();
	}
</script>

<svelte:window {onkeydown} />

<WithMap {program} round={round.id} here="dia" dayOf={(board) => chosen.on(board)} onchanged={drop}>
	{#snippet tools({ board }: AllocationMap, { refresh }: Actions)}
		{#if board.days.length > 0}
			<DayButtons days={board.days.map((value) => ({ value, name: `${whichDay(value)}${value === board.now.day ? ' · hoje' : ''}`, text: dayLineOf(dayTotal(board, value)) }))} chosen={chosen.on(board)} onchoose={(day) => chosen.choose(day)} />
		{/if}
		<div class="tools">
			<label><span>Buscar pessoa</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
			<button type="button" class="button" aria-pressed={onlyProblems} onclick={() => (onlyProblems = !onlyProblems)}>Só com problema</button>
			<button type="button" class="button" onclick={refresh}>Atualizar</button>
		</div>
	{/snippet}
	{#snippet children(map: AllocationMap, actions: Actions)}
		{@const board = map.board}
		{@const day = chosen.on(board)}
		{#if text.trim() !== ''}
			{@const found = board.people.filter((person) => isCalled(person, text))}
			<h2>{found.length === 1 ? '1 pessoa' : `${found.length} pessoas`} com este nome</h2>
			<ul class="found">{#each found as person (person.id)}{@render line(person, dayOf(board, person, day).text, actions)}{/each}</ul>
		{:else}
			{@const free = freeOn(board, day)}
			<div class="day" class:with-free={day !== null}>
				{#if day !== null}
					<details bind:open={isFreeOpen}>
						<summary>Livres neste dia <b>{free.length}</b></summary>
						<ul>{#each free as person (person.id)}{@render line(person, person.role ?? 'Sem cargo', actions)}{:else}<li>Ninguém está livre neste dia.</li>{/each}</ul>
					</details>
				{/if}
				<div><DayPlaces {map} {day} {onlyProblems} {picked} onpick={(person) => pick(person, false)} {actions} /></div>
			</div>
		{/if}
		{#if actions.mayChange}
			<!-- Always there, and always as tall: picking somebody up moves nothing. -->
			<div class="bar" class:holding={picked !== null}>
				<p tabindex="-1" bind:this={bar} role="status">{#if picked === null}Escolha uma pessoa e depois um lugar.{:else}<strong>{picked.name}</strong> Escolha o lugar novo.{/if}</p>
				{#if picked !== null}
					{@const person = picked}
					<button type="button" class="button" onclick={() => actions.open({ person, day })}>Mais opções<span class="visually-hidden"> para {firstName(person.name)}</span></button>
					<button type="button" class="button" onclick={drop}>Soltar</button>
				{/if}
			</div>
		{/if}
	{/snippet}
</WithMap>

{#snippet line(person: AllocatedPerson, note: string, actions: Actions)}
	<PersonLine {person} {note} isPicked={picked?.id === person.id} onpick={actions.mayChange ? () => pick(person, true) : undefined} onshow={() => actions.show(person)} />
{/snippet}

<style>
	.tools {
		display: grid;
		grid-template-columns: 1fr 1fr;
		align-items: end;
		gap: var(--space-2);
		max-width: 760px;
	}
	label {
		display: grid;
		grid-column: 1 / -1;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	@media (min-width: 600px) {
		.tools {
			grid-template-columns: 1fr auto auto;
		}
		label {
			grid-column: auto;
		}
	}
	.tools .button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
	}
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.found {
		max-width: 760px;
	}
	details {
		margin-bottom: var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	summary {
		min-height: 48px;
		padding: var(--space-3);
		font: 600 16px/24px var(--font-data);
		cursor: pointer;
	}
	details li:only-child {
		padding: 0 var(--space-3) var(--space-3);
	}
	@media (min-width: 900px) {
		.with-free {
			display: grid;
			grid-template-columns: minmax(0, 1fr) 340px;
			align-items: start;
			gap: var(--space-6);
		}
		/* Read after the days and before the places, and seen beside them. */
		details {
			position: sticky;
			top: var(--space-4);
			grid-column: 2;
			grid-row: 1;
			max-height: calc(100dvh - 120px);
			overflow-y: auto;
		}
		.with-free > div {
			grid-column: 1;
			grid-row: 1;
		}
	}
	.bar {
		position: sticky;
		bottom: 0;
		z-index: 2;
		display: flex;
		align-items: center;
		gap: var(--space-2);
		height: 88px;
		margin-top: var(--space-4);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-bottom: 0;
		border-radius: var(--radius-control) var(--radius-control) 0 0;
		background: var(--surface-raised);
	}
	.holding {
		border-color: var(--action);
	}
	.bar p {
		flex: 1;
		min-width: 0;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	.bar p:focus {
		outline: none;
	}
	.bar strong {
		display: -webkit-box;
		overflow: hidden;
		color: var(--ink);
		font: 600 16px/20px var(--font-data);
		-webkit-box-orient: vertical;
		-webkit-line-clamp: 2;
		line-clamp: 2;
	}
	.bar .button {
		flex: none;
		padding-inline: var(--space-3);
	}
	/* On a computer one line is enough, and the first places are seen above it. */
	@media (min-width: 900px) {
		.bar {
			height: 64px;
		}
		.bar strong {
			display: inline;
		}
	}
</style>
