<!--
	"Pessoas": a row for each person and a column for each day, to answer "what
	does Ana do, from the first day to the last?" and "who is still free?".
-->
<script lang="ts">
	import { page } from '$app/state';
	import { Sorting } from '#lib/components/sorting.svelte.ts';
	import { isCalled } from './allocation.ts';
	import AllocationPeopleTable from './components/AllocationPeopleTable.svelte';
	import WithMap, { type Actions } from './components/WithMap.svelte';
	import { WHO_INCLUDES } from './inclusion.ts';
	import { isInFilter, PEOPLE_FILTERS, peopleRows, type AllocationMap, type PeopleFilter } from './map.ts';
	import type { RoundHead } from './rounds.ts';
	import type { ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	let text = $state('');
	let filter = $state<PeopleFilter>('todos');
	/** Kept when HR asks how it is now, which draws the table anew. */
	const order = new Sorting();
	/** "Avisos" sends HR here for one person, by the number of their candidacy. */
	const asked = Number(page.url.searchParams.get('pessoa'));
</script>

<WithMap {program} round={round.id} here="pessoas" opens={asked}>
	{#snippet tools(map: AllocationMap, { refresh }: Actions)}
		{@const rows = peopleRows(map)}
		<div class="filters" role="group" aria-label="Mostrar">
			<!-- The last one is only for an event in which HR put somebody without a sign-up. -->
			{#each PEOPLE_FILTERS.filter(({ value }) => value !== 'incompletos' || filter === value || rows.some((row) => isInFilter(row, value))) as one (one.value)}
				<button type="button" class="button" aria-pressed={filter === one.value} onclick={() => (filter = one.value)}>{one.text} <b>{rows.filter((row) => isInFilter(row, one.value)).length}</b></button>
			{/each}
		</div>
		<div class="tools">
			<label><span>Buscar pessoa</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
			<button type="button" class="button" onclick={refresh}>Atualizar</button>
		</div>
	{/snippet}
	{#snippet children(map: AllocationMap, actions: Actions)}
		{@const rows = peopleRows(map)}
		{@const shown = rows.filter((row) => isCalled(row.person, text) && isInFilter(row, filter))}
		{#if actions.mayChange && map.board.including === 'may'}<p class="include"><button type="button" class="button" onclick={() => actions.open({ include: null })}>+ Incluir quem não se inscreveu</button></p>{:else if actions.mayChange && map.board.including === 'may_not'}<p class="include">{WHO_INCLUDES}</p>{/if}
		<AllocationPeopleTable board={map.board} all={rows} {shown} {order} {actions} />
		{#if shown.length === 0}<p>Ninguém assim.</p>{/if}
	{/snippet}
</WithMap>

<style>
	.filters {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-bottom: var(--space-4);
	}
	.filters b {
		margin-left: var(--space-2);
		font-variant-numeric: tabular-nums;
	}
	.filters .button[aria-pressed='true'] {
		border-color: var(--action);
		background: var(--action-soft);
	}
	.tools {
		display: grid;
		grid-template-columns: 1fr auto;
		align-items: end;
		gap: var(--space-2);
		max-width: 760px;
	}
	label {
		display: grid;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	.include {
		margin-bottom: var(--space-4);
	}
</style>
