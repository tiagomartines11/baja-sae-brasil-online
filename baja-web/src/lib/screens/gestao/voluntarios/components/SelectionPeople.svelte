<!-- The people of a selection: a tab for each result, the filters, and what HR decides about one or several. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { RESULT, RESULTS, type Candidate, type SelectionRun } from '../selection.ts';
	import type { SelectionList } from '../selectionList.svelte.ts';
	import DecideDialog from './DecideDialog.svelte';
	import FilterBar from './FilterBar.svelte';
	import ListToolbar from './ListToolbar.svelte';
	import SelectionTable from './SelectionTable.svelte';

	let {
		list,
		run,
		mayPrepare,
		mayDecide,
		isOpen,
		onrefresh
	}: {
		list: SelectionList;
		run: SelectionRun;
		/** False: only to read. */
		mayPrepare: boolean;
		mayDecide: boolean;
		isOpen: boolean;
		/** Asks for the run and the list again. */
		onrefresh: () => void;
	} = $props();

	let deciding = $state.raw<Candidate[] | null>(null);
	let undoing = $state.raw<Candidate | null>(null);
	let isReadingOthers = $state(false);
	const everybody = $derived(RESULTS.reduce((sum, result) => sum + run.counts[result], 0));

	onMount(() => void list.load());
</script>

<h2>Pessoas</h2>
<div class="tabs" role="group" aria-label="Resultado">
	{#each RESULTS as result (result)}
		<button type="button" id="tab-{result}" aria-pressed={list.filters.result === result} onclick={() => list.filter({ result })}>{RESULT[result].tab} <span>{run.counts[result]}</span></button>
	{/each}
	<button type="button" aria-pressed={list.filters.result === ''} onclick={() => list.filter({ result: '' })}>Todas <span>{everybody}</span></button>
</div>
<FilterBar text={list.filters.text} onsearch={(text) => list.filter({ text })}>
	<label>
		<span>Prioridade</span>
		<select class="input" value={list.filters.priority} onchange={(change) => list.filter({ priority: change.currentTarget.value })}>
			<option value="">Todas</option>
			{#each run.priorities as { number, name } (number)}<option value={String(number)}>{number}. {name}</option>{/each}
			<option value="sem">Sem prioridade</option>
		</select>
	</label>
	{#if run.days.length > 0}
		<label>
			<span>Com lugar neste dia</span>
			<select class="input" value={list.filters.day} onchange={(change) => list.filter({ day: change.currentTarget.value })}>
				<option value="">Todos</option>
				{#each run.days as day (day)}<option value={day}>{dayLabel(day)}</option>{/each}
			</select>
		</label>
	{/if}
	<label>
		<span>Com lugar nesta atividade</span>
		<select class="input" value={list.filters.activity} onchange={(change) => list.filter({ activity: change.currentTarget.value })}>
			<option value="">Todas</option>
			{#each run.activities as { id, name } (id)}<option value={String(id)}>{name}</option>{/each}
		</select>
	</label>
	<label>
		<span>Decisão do RH</span>
		<select class="input" value={list.filters.decided} onchange={(change) => list.filter({ decided: change.currentTarget.value })}>
			<option value="">Com ou sem</option>
			<option value="sim">Com decisão</option>
		</select>
	</label>
</FilterBar>

<ListToolbar {list} nobody="Ninguém, com esses filtros.">
	{#snippet button()}
		<div class="buttons">
			<button type="button" class="button" disabled={list.isLoading} onclick={onrefresh}>Atualizar a lista</button>
			{#if mayDecide}
				<!-- Not "disabled" when nobody is marked: after a decision the focus comes back here. -->
				<button type="button" class="button primary decide" aria-disabled={!isOpen || list.marked.length === 0} onclick={() => isOpen && list.marked.length > 0 && (deciding = list.markedPeople)}>
					Decidir{list.marked.length === 0 ? '' : ` (${list.marked.length})`}
				</button>
			{/if}
		</div>
	{/snippet}
	{#snippet more()}
		{#if list.others.length > 0}<button type="button" class="as-link" onclick={() => (isReadingOthers = true)}>Ver quem</button>{/if}
	{/snippet}
	<SelectionTable {list} {mayPrepare} {mayDecide} {isOpen} onundo={(person) => (undoing = person)} />
</ListToolbar>

{#if deciding !== null}<DecideDialog {list} people={deciding} eligibility={run.eligibility} onclose={() => (deciding = null)} />{/if}
{#if undoing !== null}
	{@const person = undoing}
	<ConfirmDialog title="Desfazer a decisão sobre {person.name}?" confirmLabel="Desfazer" confirm={() => list.undo(person)} onclose={() => (undoing = null)}>
		<p>O resultado volta a ser o que as regras dizem. O de outras pessoas pode mudar também.</p>
	</ConfirmDialog>
{/if}
{#if isReadingOthers}
	<ConfirmDialog title="Também mudou" cancelLabel="Fechar" onclose={() => (isReadingOthers = false)}>
		<ul>{#each list.others as { id, name, from, to } (id)}<li>{name}: agora {RESULT[to].text.toLowerCase()} (antes: {RESULT[from].text.toLowerCase()})</li>{/each}</ul>
	</ConfirmDialog>
{/if}

<style>
	h2 {
		margin: var(--space-8) 0 var(--space-3);
		font: 600 20px/28px var(--font-data);
	}
	.tabs {
		display: grid;
		grid-template-columns: repeat(2, 1fr);
		gap: var(--space-2);
		margin-bottom: var(--space-4);
	}
	.tabs button {
		min-height: 56px;
		padding: var(--space-1) var(--space-2);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 600 15px/20px var(--font-data);
		cursor: pointer;
	}
	.tabs button:last-child {
		grid-column: span 2;
	}
	.tabs button[aria-pressed='true'] {
		border-color: var(--action);
		box-shadow: inset 0 -3px 0 var(--action);
	}
	.tabs span {
		display: block;
		font-size: 18px;
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
	}
	.decide {
		/* The count comes and goes: the button stays as wide. */
		width: 140px;
	}
	ul {
		margin: 0;
		padding-left: var(--space-6);
	}
	@media (min-width: 800px) {
		.tabs {
			grid-template-columns: repeat(5, 1fr);
		}
		.tabs button:last-child {
			grid-column: auto;
		}
	}
</style>
