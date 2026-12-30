<!-- How many people gave each answer to one question. -->
<script lang="ts">
	import { Sorting, sortRows } from '#lib/components/sorting.svelte.ts';
	import { answerName, type ItemTotals } from '../items.ts';
	import SortHeader from './SortHeader.svelte';

	let { question }: { question: NonNullable<ItemTotals['questions']>[number] } = $props();
	const sorting = new Sorting();
	const answers = $derived(sortRows(question.answers, sorting.sort, (answer, column) => (column === 'name' ? answerName(answer) : answer.people)));
</script>

<table>
	<caption>
		{question.text}
		{#if question.unconfirmed > 0}<small>Já inclui {question.unconfirmed} ainda não {question.unconfirmed === 1 ? 'confirmada' : 'confirmadas'}.</small>{/if}
	</caption>
	<thead><tr><SortHeader list={sorting} code="name" label="Resposta" /><SortHeader list={sorting} code="people" label="Pessoas" isNumeric /></tr></thead>
	<tbody>
		{#each answers as answer (answer.kind + answer.label)}<tr><th scope="row">{answerName(answer)}</th><td>{answer.people}</td></tr>{/each}
	</tbody>
</table>

<style>
	table {
		width: 100%;
		margin-bottom: var(--space-6);
		border-collapse: collapse;
	}
	caption {
		padding-bottom: var(--space-2);
		font: 600 16px/24px var(--font-data);
		text-align: left;
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-weight: 400;
		font-size: 15px;
	}
	tbody th,
	td {
		padding: var(--space-2);
		border-top: 1px solid var(--line);
		line-height: 24px;
		overflow-wrap: anywhere;
	}
	tbody th {
		font-weight: 400;
		text-align: left;
	}
	td {
		width: 96px;
		text-align: right;
		font-variant-numeric: tabular-nums;
	}
</style>
