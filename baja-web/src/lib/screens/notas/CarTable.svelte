<!--
	Every present car of the prova, with every column. The car's number stays
	in view while the table slides sideways. Every column and row has a fixed
	size, so a value saved by another judge changes only its own cell. No row
	changes place either, whatever column the list is sorted by (carList.svelte.ts).
-->
<script lang="ts">
	import { goto } from '$app/navigation';
	import { sortRows, type ColumnSort } from '#lib/components/columnSort.ts';
	import ColumnSortHeader from '#lib/components/ColumnSortHeader.svelte';
	import SidewaysScroller from '#lib/components/SidewaysScroller.svelte';
	import type { CarList } from './carList.svelte.ts';
	import { carSortValue, fieldColumn } from './carSorting.ts';
	import { carStatus } from './carStatus.ts';
	import type { ProvaModel } from './prova.svelte.ts';
	import { displayValue, type ScoreField } from './scoreForm.ts';
	import { count } from './texts.ts';

	let { model, list, address, lastCar }: { model: ProvaModel; list: CarList; address: string; /** The car the person has just come from. */ lastCar: number | null } = $props();

	const layout = $derived(model.layout!);
	const isRolling = $derived(layout.kind === 'rolling');
	const fields = $derived(isRolling ? [] : layout.fields);

	const CAR_WIDTH = 92;
	const TEAM_WIDTH = 210;
	const STATUS_WIDTH = 150;
	const widthOf = (field: ScoreField) => (field.multiple ? 200 : field.type === 'enum' ? 150 : 120);
	const width = $derived(CAR_WIDTH + TEAM_WIDTH + STATUS_WIDTH + fields.reduce((sum, field) => sum + widthOf(field), 0));
	let room = $state(0);

	/** In the list's own order: by number. */
	const rows = $derived(
		layout.numbers.map((number) => {
			const car = model.car(number);
			const pending = isRolling ? undefined : model.pending(number);
			// What this person saved is shown at once, marked as not sent.
			const own: Record<string, string> = pending ? Object.fromEntries(Object.entries(pending.action === 'clear' ? {} : pending.values).map(([code, value]) => [code, String(value)])) : {};
			const values = pending ? { ...Object.fromEntries(fields.filter((field) => field.counted).map((field) => [field.code, car?.values[field.code] ?? ''])), ...own } : (car?.values ?? {});
			const isGone = !model.isPresent(number);
			const status = carStatus(layout, values, pending, model.isStuck(number), number in model.drafts);
			return { number, team: car?.team ?? '', values, entries: car?.entries.length ?? 0, isGone, status, statusText: isGone ? 'não está mais presente' : status.text };
		})
	);
	const shown = $derived.by(() => {
		const byNumber = new Map(rows.map((row) => [row.number, row]));
		// Sorted by a field that an update of the form took away: no header would say so.
		const isColumnGone = list.sort !== null && list.sort.column.startsWith('field:') && !fields.some((field) => fieldColumn(field.code) === list.sort?.column);
		return (isColumnGone ? layout.numbers : list.arrange(layout.numbers)).map((number) => byNumber.get(number)!);
	});

	function sortBy(sort: ColumnSort) {
		list.choose(sort, sort === null ? [] : sortRows(rows, (row) => carSortValue(row, sort.column, fields), sort.direction).map(({ number }) => number));
	}

	function open(event: MouseEvent, number: number) {
		// The number is a real link; the rest of the row is only a bigger target.
		if (event.target instanceof HTMLElement && event.target.closest('a')) return;
		void goto(`${address}&carro=${number}`);
	}

	/** Back from a car: the list opens where that car is. */
	function showRow(row: HTMLElement, isLast: boolean) {
		if (isLast) row.scrollIntoView({ block: 'center' });
	}
</script>

<div bind:clientWidth={room}>
	<SidewaysScroller scrolls={room > 0 && width > room} label="Carros e notas" bind:scrolledBy={list.scrolledBy}>
		<table style:width="{width}px">
			<colgroup>
				<col style:width="{CAR_WIDTH}px" />
				<col style:width="{TEAM_WIDTH}px" />
				<col style:width="{STATUS_WIDTH}px" />
				{#each fields as field (field.code)}<col style:width="{widthOf(field)}px" />{/each}
			</colgroup>
			<thead>
				<tr>
					<ColumnSortHeader column="car" label="Carro" class="car" sort={list.sort} onsort={sortBy} />
					<ColumnSortHeader column="team" label="Equipe" sort={list.sort} onsort={sortBy} />
					<ColumnSortHeader column={isRolling ? 'entries' : 'status'} label={isRolling ? 'Lançamentos' : 'Situação'} sort={list.sort} onsort={sortBy} />
					{#each fields as field (field.code)}
						<ColumnSortHeader column={fieldColumn(field.code)} label={field.name} sort={list.sort} onsort={sortBy} />
					{/each}
				</tr>
			</thead>
			<tbody>
				{#each shown as row (row.number)}
					<tr class:gone={row.isGone} onclick={(event) => open(event, row.number)} {@attach (element) => showRow(element, row.number === lastCar)}>
						<th scope="row" class="car"><a href="{address}&carro={row.number}">{row.number}</a></th>
						<td title={row.team}>{row.team}</td>
						{#if isRolling}
							<td>{row.isGone ? row.statusText : row.entries === 0 ? '–' : count(row.entries, 'lançamento', 'lançamentos')}</td>
						{:else}
							<td class="state {row.status.kind}">{row.statusText}</td>
							{#each fields as field (field.code)}
								{@const value = displayValue(field, row.values[field.code])}
								<td class:missing={value === ''} title={value}>{value === '' ? '–' : value}</td>
							{/each}
						{/if}
					</tr>
				{/each}
			</tbody>
		</table>
	</SidewaysScroller>
</div>

<style>
	table {
		border-collapse: separate;
		border-spacing: 0;
		table-layout: fixed;
	}
	td {
		padding: 0 var(--space-3);
		text-align: left;
	}
	/* The headers are another component's: ":global" reaches them there. */
	thead {
		--header-side: var(--space-3);
	}
	thead :global(th) {
		background: var(--surface);
	}
	tbody tr {
		--row: var(--surface);
		height: 48px;
		background: var(--row);
		cursor: pointer;
	}
	tbody tr:nth-child(even) {
		--row: var(--row-alternate);
	}
	tbody tr:hover {
		--row: var(--row-hover);
	}
	td {
		overflow: hidden;
		font: 600 17px/22px var(--font-data);
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	th.car,
	thead :global(th.car) {
		position: sticky;
		left: 0;
		z-index: 2;
		border-right: 1px solid var(--line);
	}
	tbody .car {
		padding: 0;
		background: var(--row);
	}
	.car a {
		display: flex;
		align-items: center;
		height: 48px;
		padding: 0 var(--space-3);
		color: var(--ink);
		font: 700 26px/32px var(--font-display);
	}
	.car a:focus-visible {
		outline-offset: -2px;
	}
	.missing,
	.empty {
		color: var(--ink-faint);
	}
	.complete {
		color: var(--ok);
	}
	.partial,
	.waiting,
	.draft {
		color: var(--warn);
	}
	.attention {
		color: var(--danger);
	}
	.gone td {
		opacity: 0.6;
	}
</style>
