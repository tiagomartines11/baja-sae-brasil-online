<!--
	"Mapa": the whole event on one screen, activities by days, to see at once where
	people are missing. Touching a cell opens who is there, and who could go.
-->
<script lang="ts">
	import { MediaQuery } from 'svelte/reactivity';
	import { Sorting } from '#lib/components/sorting.svelte.ts';
	import { allocationAddress, whichDay } from './allocation.ts';
	import { ChosenDay, withDay } from './chosenDay.svelte.ts';
	import CellDialog from './components/CellDialog.svelte';
	import DayButtons from './components/DayButtons.svelte';
	import MapTable from './components/MapTable.svelte';
	import WithMap, { type Actions } from './components/WithMap.svelte';
	import { dayLineOf, dayTotal, isShort, keyOf, rowsOf, type AllocationMap } from './map.ts';
	import type { RoundHead } from './rounds.ts';
	import type { ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	// svelte-ignore state_referenced_locally (another round draws the page anew)
	const chosen = new ChosenDay(allocationAddress(program.id, round.id));
	/** Kept when HR asks how it is now, which draws the table anew. */
	const order = new Sorting();
	const isPhone = new MediaQuery('max-width: 899px');
	let onlyShort = $state(false);
	let opened = $state.raw<{ activity: number; day: string | null } | null>(null);
	/** How many changes were saved from the window of a cell. */
	let changes = $state(0);
	const addressOf = (day: string | null) => withDay(allocationAddress(program.id, round.id, 'dia'), day);
</script>

<WithMap {program} round={round.id} here="" dayOf={(board) => opened?.day ?? chosen.on(board)} onchanged={() => changes++}>
	{#snippet tools({ board }: AllocationMap, { refresh }: Actions)}
		{#if isPhone.current && board.days.length > 0}
			<DayButtons days={board.days.map((value) => ({ value, name: `${whichDay(value)}${value === board.now.day ? ' · hoje' : ''}`, text: dayLineOf(dayTotal(board, value)) }))} chosen={chosen.on(board)} onchoose={(day) => chosen.choose(day)} />
		{/if}
		<div class="tools">
			<button type="button" class="button" aria-pressed={onlyShort} onclick={() => (onlyShort = !onlyShort)}>Só onde falta gente</button>
			<button type="button" class="button" onclick={refresh}>Atualizar</button>
		</div>
	{/snippet}
	{#snippet children(map: AllocationMap, actions: Actions)}
		{@const board = map.board}
		{@const days = board.days.length === 0 ? [null] : isPhone.current ? [chosen.on(board)] : board.days}
		{@const all = rowsOf(board)}
		{@const shown = onlyShort ? all.filter(({ cells }) => days.some((day) => isShort(cells.get(keyOf(day))))) : all}
		<MapTable {board} {all} {shown} {days} {order} {addressOf} onopen={(activity, day) => (opened = { activity, day })} />
		{#if shown.length === 0}<p>{onlyShort ? 'Não falta ninguém.' : 'A demanda não pede ninguém ainda.'}</p>{/if}
		{#if opened !== null}
			{#key opened}<CellDialog program={program.id} round={round.id} {map} activity={opened.activity} day={opened.day} {actions} {changes} dayAddress={addressOf(opened.day)} onclose={() => (opened = null)} />{/key}
		{/if}
	{/snippet}
</WithMap>

<style>
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
	}
	.tools .button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
	}
</style>
