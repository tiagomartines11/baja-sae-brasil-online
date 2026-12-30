<!--
	"Pessoas": a row for each person and a column for each day. For HR at a
	computer, who asks "what does Ana do, from the first day to the last?".
-->
<script lang="ts">
	import { page } from '$app/state';
	import { Sorting } from '#lib/components/sorting.svelte.ts';
	import { dayOf, isCalled, type Allocation } from './allocation.ts';
	import AllocationPeopleTable from './components/AllocationPeopleTable.svelte';
	import type { Start } from './components/ChangeDialog.svelte';
	import { WHO_INCLUDES } from './inclusion.ts';
	import WithBoard from './components/WithBoard.svelte';
	import type { RoundHead } from './rounds.ts';
	import type { ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	let text = $state('');
	let onlyFree = $state(false);
	/** Those HR put here without a sign-up, until they do their part. */
	let onlyIncomplete = $state(false);
	/** Kept when HR asks how it is now, which draws the table anew. */
	const order = new Sorting();
	/** "Avisos" sends HR here for one person, by the number of their candidacy. */
	const asked = Number(page.url.searchParams.get('pessoa'));
	const isFreeOn = (board: Allocation, person: Allocation['people'][number], day: string) => {
		const { line, canCome } = dayOf(board, person, day);
		return line === null && canCome;
	};
	const isFree = (board: Allocation, person: Allocation['people'][number]) => board.days.some((day) => isFreeOn(board, person, day));
</script>

<WithBoard program={program.id} mayPrepare={program.may_prepare} round={round.id} here="pessoas" opens={asked}>
	{#snippet tools(board: Allocation, refresh: () => Promise<void>)}
		<div class="tools">
			<label><span>Buscar pessoa</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
			<button type="button" class="button" aria-pressed={onlyFree} onclick={() => (onlyFree = !onlyFree)}>Só com dia livre</button>
			<button type="button" class="button" onclick={refresh}>Atualizar</button>
			{#if board.people.some(({ included }) => included?.must_complete)}<button type="button" class="button wide-button" aria-pressed={onlyIncomplete} onclick={() => (onlyIncomplete = !onlyIncomplete)}>Só quem falta completar o cadastro</button>{/if}
		</div>
	{/snippet}
	{#snippet children(board: Allocation, open: (start: Start) => void)}
		{@const shown = board.people.filter((person) => isCalled(person, text) && (!onlyFree || isFree(board, person)) && (!onlyIncomplete || person.included?.must_complete === true))}
		{#if board.including === 'may'}<p class="include"><button type="button" class="button" onclick={() => open({ include: null })}>+ Incluir quem não se inscreveu</button></p>{:else if board.including === 'may_not'}<p class="include">{WHO_INCLUDES}</p>{/if}
		<AllocationPeopleTable {board} {shown} {order} {open} />
		{#if shown.length === 0}<p>Ninguém assim.</p>{/if}
	{/snippet}
</WithBoard>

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
	.include {
		margin-bottom: var(--space-4);
	}
	.wide-button {
		grid-column: 1 / -1;
		justify-self: start;
	}
</style>
