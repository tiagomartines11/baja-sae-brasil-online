<!--
	Every present car of the prova, with every column. The car's number stays
	in view while the table slides sideways. Every column and row has a fixed
	size, so a value saved by another judge changes only its own cell.
-->
<script lang="ts">
	import { goto } from '$app/navigation';
	import SidewaysScroller from '#lib/components/SidewaysScroller.svelte';
	import { carStatus } from './carStatus.ts';
	import type { ProvaModel } from './prova.svelte.ts';
	import { displayValue, type ScoreField } from './scoreForm.ts';
	import { count } from './texts.ts';

	let { model, address, lastCar }: { model: ProvaModel; address: string; /** The car the person has just come from. */ lastCar: number | null } = $props();

	const layout = $derived(model.layout!);
	const isRolling = $derived(layout.kind === 'rolling');
	const fields = $derived(isRolling ? [] : layout.fields);

	const CAR_WIDTH = 92;
	const TEAM_WIDTH = 210;
	const STATUS_WIDTH = 150;
	const widthOf = (field: ScoreField) => (field.multiple ? 200 : field.type === 'enum' ? 150 : 104);
	const width = $derived(CAR_WIDTH + TEAM_WIDTH + STATUS_WIDTH + fields.reduce((sum, field) => sum + widthOf(field), 0));
	let room = $state(0);

	const rows = $derived(
		layout.numbers.map((number) => {
			const car = model.car(number);
			const pending = isRolling ? undefined : model.pending(number);
			// What this person saved is shown at once, marked as not sent.
			const own: Record<string, string> = pending ? Object.fromEntries(Object.entries(pending.action === 'clear' ? {} : pending.values).map(([code, value]) => [code, String(value)])) : {};
			const values = pending ? { ...Object.fromEntries(fields.filter((field) => field.counted).map((field) => [field.code, car?.values[field.code] ?? ''])), ...own } : (car?.values ?? {});
			return { number, team: car?.team ?? '', values, entries: car?.entries.length ?? 0, isGone: !model.isPresent(number), status: carStatus(layout, values, pending, model.isStuck(number), number in model.drafts) };
		})
	);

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
	<SidewaysScroller scrolls={room > 0 && width > room} label="Carros e notas">
		<table style:width="{width}px">
			<colgroup>
				<col style:width="{CAR_WIDTH}px" />
				<col style:width="{TEAM_WIDTH}px" />
				<col style:width="{STATUS_WIDTH}px" />
				{#each fields as field (field.code)}<col style:width="{widthOf(field)}px" />{/each}
			</colgroup>
			<thead>
				<tr>
					<th scope="col" class="car">Carro</th>
					<th scope="col">Equipe</th>
					<th scope="col">{isRolling ? 'Lançamentos' : 'Situação'}</th>
					{#each fields as field (field.code)}
						<th scope="col">{field.name}</th>
					{/each}
				</tr>
			</thead>
			<tbody>
				{#each rows as row (row.number)}
					<tr class:gone={row.isGone} onclick={(event) => open(event, row.number)} {@attach (element) => showRow(element, row.number === lastCar)}>
						<th scope="row" class="car"><a href="{address}&carro={row.number}">{row.number}</a></th>
						<td title={row.team}>{row.team}</td>
						{#if isRolling}
							<td>{row.isGone ? 'não está mais presente' : row.entries === 0 ? '–' : count(row.entries, 'lançamento', 'lançamentos')}</td>
						{:else}
							<td class="state {row.status.kind}">{row.isGone ? 'não está mais presente' : row.status.text}</td>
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
	th,
	td {
		padding: 0 var(--space-3);
		text-align: left;
	}
	thead th {
		padding-top: var(--space-2);
		padding-bottom: var(--space-2);
		border-bottom: 1px solid var(--line-strong);
		background: var(--surface);
		color: var(--ink-muted);
		font: 600 15px/18px var(--font-data);
		overflow-wrap: anywhere;
		vertical-align: bottom;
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
	.car {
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
