<!-- The lines of a day. The number of people is changed right here, and the line stays where it is. On a phone, a small card each. -->
<script lang="ts">
	import { KeptSorting, type Sorting } from '#lib/components/sorting.svelte.ts';
	import { activitiesLine, askedFor, lineHours, lineName, lineValue, type DemandLine } from '../demand.ts';
	import type { DemandBoard, Row } from '../demandBoard.svelte.ts';
	import { ApiError } from '#lib/api/client.ts';
	import SortHeader from './SortHeader.svelte';
	import SortSelect from './SortSelect.svelte';

	let { board, rows, order, mayPrepare, canMark, marked = $bindable(), onedit }: { board: DemandBoard; /** Those of the day. */ rows: Row[]; order: Sorting; /** False: only to read. The notes, which HR and the leaders write for themselves, do not come from the server. */ mayPrepare: boolean; canMark: boolean; marked: number[]; onedit: (line: DemandLine) => void } = $props();
	const COLUMNS = $derived([{ code: 'activities', label: 'Atividades' }, { code: 'people', label: 'Pessoas' }, { code: 'hours', label: 'Horas' }, { code: 'who', label: 'Quem pode' }, ...(mayPrepare ? [{ code: 'note', label: 'Observação' }] : [])]);
	// svelte-ignore state_referenced_locally (the page has one, and the same always)
	const sorting = new KeptSorting<Row>(order, () => board.rows, ({ key }) => key, ({ line }, column) => lineValue(board.demand, line, column));

	async function setPeople(row: Row, input: HTMLInputElement) {
		await board.setPeople(row, input.valueAsNumber);
		// Refused: the field says again what is on file.
		input.value = String(board.rows.find(({ key }) => key === row.key)?.line.people ?? '');
	}
	async function setClosed(line: DemandLine) {
		try {
			await board.setClosed(line, !line.is_closed);
		} catch (cause) {
			board.say(cause instanceof ApiError ? cause.message : 'Não deu certo. Tente de novo em instantes.', true);
		}
	}
</script>

{#if rows.length === 0}
	<p>Nenhuma linha ainda.</p>
{:else}
	<SortSelect list={sorting} columns={COLUMNS} usual="A ordem das atividades" />
	<table>
		<thead>
			<tr>{#if canMark}<th class="mark"><span class="visually-hidden">Marcar</span></th>{/if}{#each COLUMNS as { code, label } (code)}<SortHeader list={sorting} {code} {label} />{/each}{#if mayPrepare}<th class="actions"><span class="visually-hidden">O que fazer</span></th>{/if}</tr>
		</thead>
		<tbody>
			{#each sorting.arrange(rows) as row (row.key)}
				{@const { line, isSaving } = row}
				{@const name = lineName(line)}
				<tr class:closed={line.is_closed}>
					{#if canMark}<td class="mark"><input type="checkbox" aria-label="Marcar {name}" value={line.id} disabled={!line.may_change || line.is_closed || isSaving} bind:group={marked} /></td>{/if}
					<td class="activities"><strong>{activitiesLine(line)}</strong></td>
					<td class="people">
						<!-- The same field while it is saved and when it is closed, so that no line changes height. -->
						{#if mayPrepare && (line.may_change || isSaving)}
							<input class="input" type="number" inputmode="numeric" min="1" max="1000" aria-label="Pessoas em {name}" value={line.people} readonly={isSaving} disabled={line.is_closed} onchange={(event) => setPeople(row, event.currentTarget)} />
						{:else}<span class="number">{line.people}</span>{/if}
						<span class="phone">{line.people === 1 ? 'pessoa' : 'pessoas'}</span>
						{#if (line.placed ?? 0) > 0}<small>{line.placed} já {line.placed === 1 ? 'contada' : 'contadas'}</small>{/if}
					</td>
					<td class="hours">{line.day === null ? '' : lineHours(line)}</td>
					<td class="who">{askedFor(line) || 'Qualquer pessoa'}</td>
					{#if mayPrepare}
						<td class="note">{line.note ?? ''}</td>
						<td class="actions">
							{#if isSaving && line.id === -1}
								<span class="saving">Salvando…</span>
							{:else if !line.may_change}
								<span class="muted">Também é de outra liderança. Quem muda é o RH.</span>
							{:else}
								<button type="button" class="as-link" class:away={line.is_closed} onclick={() => onedit(line)}>Editar<span class="visually-hidden"> {name}</span></button>
								<button type="button" class="as-link turn" disabled={isSaving} onclick={() => setClosed(line)}>{line.is_closed ? 'Reabrir' : 'Fechar'}<span class="visually-hidden"> {name}</span></button>
							{/if}
						</td>
					{/if}
				</tr>
			{/each}
		</tbody>
	</table>
{/if}

<style>
	table {
		width: 100%;
		border-collapse: collapse;
		table-layout: fixed;
	}
	th {
		padding: var(--space-2);
		border-bottom: 1px solid var(--line-strong);
		color: var(--ink-muted);
		font: 600 14px/20px var(--font-data);
		text-align: left;
	}
	td {
		height: 65px;
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	tbody tr:hover {
		background: var(--row-hover);
	}
	.mark {
		width: 44px;
	}
	.mark input {
		width: 20px;
		height: 20px;
		accent-color: var(--action);
	}
	/* The headers are in SortHeader.svelte. */
	thead :global(.people) {
		width: 112px;
	}
	.people .input {
		width: 88px;
	}
	thead :global(.hours) {
		width: 132px;
	}
	thead :global(.who),
	thead :global(.note) {
		width: 18%;
	}
	.actions {
		width: 156px;
	}
	.saving {
		display: inline-block;
		padding: 10px 0;
		line-height: 24px;
	}
	/* As wide with one word as with the other, and its room stays when it is not there. */
	.turn {
		min-width: 64px;
		margin-left: var(--space-3);
		text-align: left;
	}
	.away {
		visibility: hidden;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	.closed strong,
	.closed .number {
		color: var(--ink-muted);
		text-decoration: line-through;
	}
	small,
	.muted {
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	small {
		display: block;
	}
	.phone {
		display: none;
	}
	@media (max-width: 899px) {
		table,
		tbody,
		td {
			display: block;
		}
		thead {
			display: none;
		}
		tbody tr {
			display: grid;
			grid-template-columns: 1fr auto;
			align-items: center;
			gap: 0 var(--space-3);
			padding: var(--space-3) 0;
			border-bottom: 1px solid var(--line);
		}
		tbody td:nth-child(n) {
			width: auto;
			height: auto;
			grid-column: 1 / -1;
			padding: 2px 0;
			border: 0;
		}
		tbody td.mark:nth-child(n) {
			grid-column: 2;
			grid-row: 1;
		}
		tbody td.activities:nth-child(n) {
			grid-column: 1;
			grid-row: 1;
		}
		td:empty {
			display: none;
		}
		.phone {
			display: inline;
		}
	}
</style>
