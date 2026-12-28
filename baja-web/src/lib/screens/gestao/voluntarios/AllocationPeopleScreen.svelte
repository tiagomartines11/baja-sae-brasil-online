<!--
	"Pessoas": a row for each person and a column for each day. For HR at a
	computer, who asks "what does Ana do, from the first day to the last?". On a
	phone the names stay in place and the days slide under a finger.
-->
<script lang="ts">
	import { page } from '$app/state';
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import { dayOf, isCalled, whichDay, type Allocation } from './allocation.ts';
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
	/** "Avisos" sends HR here for one person, by the number of their candidacy. */
	const asked = Number(page.url.searchParams.get('pessoa'));
	const isFreeOn = (board: Allocation, person: Allocation['people'][number], day: string) => {
		const { line, canCome } = dayOf(board, person, day);
		return line === null && canCome;
	};
	const isFree = (board: Allocation, person: Allocation['people'][number]) => board.days.some((day) => isFreeOn(board, person, day));
</script>

<WithBoard program={program.id} round={round.id} here="pessoas" opens={asked}>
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
		{@const days = board.days.length === 0 ? [null] : board.days}
		<!-- It slides sideways, so the keyboard has to reach it too. -->
		<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
		<div class="wide" role="region" aria-label="Pessoas e dias" tabindex="0">
			<table>
				<thead><tr><th scope="col">{shown.length === 1 ? '1 pessoa' : `${shown.length} pessoas`}</th>{#each days as day (day)}<th scope="col">{whichDay(day)}</th>{/each}</tr></thead>
				<tbody>
					{#each shown as person (person.id)}
						<tr>
							<th scope="row"><div><PersonPhoto code={person.photo} name={person.name} pixels={32} /><span>{person.name}<small>{person.role ?? 'Sem cargo'}</small>{#if person.included !== null}<small class:free={person.included.must_complete}>{person.included.must_complete ? 'Falta completar o cadastro' : 'Entrou sem inscrição'}</small>{/if}</span></div></th>
							{#each days as day (day)}
								{@const now = dayOf(board, person, day)}
								<td><button type="button" class:free={now.line === null && now.canCome} class:away={!now.canCome} onclick={() => open({ person, day })}><span class="visually-hidden">{person.name}, {whichDay(day)}: </span>{now.text}</button></td>
							{/each}
						</tr>
					{/each}
				</tbody>
			</table>
		</div>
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
	.wide {
		overflow-x: auto;
	}
	table {
		width: 100%;
		border-collapse: collapse;
	}
	th {
		padding: var(--space-2);
		font: 600 15px/20px var(--font-data);
		text-align: left;
	}
	th:first-child {
		position: sticky;
		left: 0;
		z-index: 1;
		width: 220px;
		min-width: 168px;
		background: var(--bg);
	}
	th div {
		display: flex;
		align-items: center;
		gap: var(--space-2);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-weight: 400;
		font-size: 14px;
	}
	tr {
		border-bottom: 1px solid var(--line);
	}
	td {
		min-width: 132px;
		padding: 0;
	}
	td button {
		width: 100%;
		min-height: 56px;
		padding: var(--space-1) var(--space-2);
		border: 0;
		background: none;
		color: var(--ink);
		font: 400 15px/20px var(--font-body);
		text-align: left;
		cursor: pointer;
	}
	td button:hover {
		background: var(--action-soft);
	}
	.free {
		color: var(--warn);
	}
	.away {
		color: var(--ink-muted);
	}
</style>
