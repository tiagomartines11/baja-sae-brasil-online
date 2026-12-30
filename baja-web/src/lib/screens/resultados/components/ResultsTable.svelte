<!--
	A results table. Every column is always shown, with its header.

	Column widths are worked out from the text (src/lib/screens/resultados/columnWidths.ts),
	so no header or value is cut. If the columns need more room than there is
	(typically on a phone), the table scrolls sideways (see SidewaysScroller); the position and the
	car number stay in place while it does, so a row can always be identified.

	Widths do not change while a live event refreshes, so nothing moves.

	Sorting: pressing a column's header sorts by it, pressing again reverses,
	and "Pos." returns to the official order. This component only reports the
	choice (onSort); the page does the sorting. It is older than SortHeader.svelte,
	and its usual order has a column of its own, so it does not use it.
-->
<script lang="ts">
	import {
		fitColumns,
		longestLineInColumn,
		PLATE_COLUMN_WIDTH,
		POSITION_COLUMN_WIDTH,
		valueColumnWidth
	} from '#lib/screens/resultados/columnWidths.ts';
	import {
		choiceAfterPressing,
		isSameColumn,
		type SortChoice,
		type SortColumn
	} from '#lib/screens/resultados/sorting.ts';
	import type { DisplayRow, ValueColumn } from '#lib/screens/resultados/tableModel.ts';
	import CellValue from './CellValue.svelte';
	import Plate from './Plate.svelte';
	import SidewaysScroller from '#lib/components/SidewaysScroller.svelte';
	import TableHints from './TableHints.svelte';
	import TeamCell from './TeamCell.svelte';

	let {
		valueColumns,
		rows,
		availableWidth,
		sortChoice,
		onSort,
		teamAddressFor,
		highlightedCarNumber = null,
		scrolledBy = $bindable(0)
	}: {
		valueColumns: ValueColumn[];
		/** Already in the order to draw them. */
		rows: DisplayRow[];
		/** Width in pixels of the space this table sits in, measured by the page. */
		availableWidth: number;
		/** What the rows are currently sorted by. */
		sortChoice: SortChoice;
		/** Called with the new choice when the visitor asks for another order. */
		onSort: (choice: SortChoice) => void;
		/** Address of the page with all the results of a team. */
		teamAddressFor: (carNumber: number) => string;
		/** A team whose row is marked, when the visitor arrives from that team's page. */
		highlightedCarNumber?: number | null;
		/** How far it was slid sideways, for whoever draws it anew (SidewaysScroller). */
		scrolledBy?: number;
	} = $props();

	let tableBody = $state<HTMLElement>();

	// Arriving from a team's page: bring that team's row into view, once.
	let hasShownHighlight = false;
	$effect(() => {
		if (hasShownHighlight || highlightedCarNumber === null || !tableBody) return;
		const row = tableBody.querySelector('tr.highlighted');
		if (!row) return;
		hasShownHighlight = true;
		row.scrollIntoView({ block: 'center' });
	});

	/** The frame around the table has a 1px border on each side, which the table cannot use. */
	const FRAME_BORDERS = 2;

	/** The width each value column's text needs. */
	const neededValueWidths = $derived(
		valueColumns.map((column, columnIndex) =>
			valueColumnWidth(
				column.header,
				longestLineInColumn(rows.map((row) => row.valueLines[columnIndex])),
				column.isNumeric
			)
		)
	);

	/** The widths actually used, for the room there is (scrolling sideways if it is too little). */
	const fitted = $derived(fitColumns(neededValueWidths, availableWidth - FRAME_BORDERS));
	const scrollsSideways = $derived(fitted.scrollsSideways);

	function pressHeader(column: SortColumn, columnIsNumeric: boolean) {
		onSort(choiceAfterPressing(sortChoice, column, columnIsNumeric));
	}

	/** For screen readers: how a header's column is sorted, if it is. */
	function ariaSortFor(column: SortColumn): 'ascending' | 'descending' | undefined {
		return isSameColumn(sortChoice.column, column) ? sortChoice.direction : undefined;
	}
</script>

{#snippet sortArrow(column: SortColumn)}
	<!-- Always takes its space, so a header keeps its size when sorted. -->
	<span
		class="arrow"
		class:shown={isSameColumn(sortChoice.column, column)}
		class:descending={sortChoice.direction === 'descending'}
		aria-hidden="true"
	></span>
{/snippet}

<TableHints {scrollsSideways} />

<SidewaysScroller scrolls={scrollsSideways} label="Tabela de resultados" bind:scrolledBy>
	<table style:width="{fitted.tableWidth}px">
		<colgroup>
			<col style:width="{POSITION_COLUMN_WIDTH}px" />
			<col style:width="{PLATE_COLUMN_WIDTH}px" />
			<col style:width="{fitted.teamColumnWidth}px" />
			{#each fitted.valueColumnWidths as width, columnIndex (columnIndex)}
				<col style:width="{width}px" />
			{/each}
		</colgroup>
		<thead>
			<tr>
				<th class="position stays-put" aria-sort={ariaSortFor('ranking')}>
					<button type="button" onclick={() => pressHeader('ranking', true)}>Pos.</button>
				</th>
				<th class="plate stays-put" aria-sort={ariaSortFor('carNumber')}>
					<!-- "false": a car number is a label, not a score, so it starts from the lowest. -->
					<button type="button" onclick={() => pressHeader('carNumber', false)}>
						Nº{@render sortArrow('carNumber')}
					</button>
				</th>
				<th aria-sort={ariaSortFor('teamName')}>
					<button type="button" onclick={() => pressHeader('teamName', false)}>
						Equipe{@render sortArrow('teamName')}
					</button>
				</th>
				{#each valueColumns as column, columnIndex (column.indexInApi)}
					<th class:numeric={column.isNumeric} aria-sort={ariaSortFor({ valueColumn: columnIndex })}>
						<!-- In a right-aligned column the arrow goes before the name, so the
						     name ends exactly where the numbers under it end. -->
						<button type="button" onclick={() => pressHeader({ valueColumn: columnIndex }, column.isNumeric)}>
							{#if column.isNumeric}{@render sortArrow({ valueColumn: columnIndex })}{/if}{column.header}{#if !column.isNumeric}{@render sortArrow({ valueColumn: columnIndex })}{/if}
						</button>
					</th>
				{/each}
			</tr>
		</thead>
		<tbody bind:this={tableBody}>
			{#each rows as row (row.key)}
				<tr class:disqualified={row.isDisqualified} class:highlighted={row.carNumber === highlightedCarNumber}>
					<td
						class="position stays-put"
						class:gold={row.podiumPlace === 1}
						class:silver={row.podiumPlace === 2}
						class:bronze={row.podiumPlace === 3}
					>
						<span class="place">{row.positionText}</span>
					</td>
					<td class="plate stays-put"><Plate carNumber={row.carNumber} /></td>
					<td>
						<TeamCell
							carNumber={row.carNumber}
							teamName={row.teamName}
							schoolName={row.schoolName}
							resultsAddress={teamAddressFor(row.carNumber)}
						/>
					</td>
					{#each valueColumns as column, columnIndex (column.indexInApi)}
						<td class:numeric={column.isNumeric} class:ranking={column.isRanking}>
							<CellValue lines={row.valueLines[columnIndex]} />
						</td>
					{/each}
				</tr>
			{/each}
		</tbody>
	</table>
</SidewaysScroller>

<style>
	table {
		border-collapse: separate;
		border-spacing: 0;
		/* "fixed" makes the browser respect the widths set in <colgroup>. */
		table-layout: fixed;
		font: 500 15px/20px var(--font-data);
		font-variant-numeric: tabular-nums;
	}
	th {
		position: sticky;
		top: 0;
		z-index: 1;
		padding: 10px var(--space-3);
		background: var(--surface-sunken);
		border-bottom: 1px solid var(--line);
		color: var(--ink-muted);
		font: 600 13px/16px var(--font-data);
		text-align: left;
		white-space: nowrap;
	}
	th[aria-sort] {
		color: var(--ink);
	}
	/* A header is a button: pressing it sorts by that column. */
	th button {
		display: inline-flex;
		align-items: center;
		/* No side padding: the name lines up with the values of its column. */
		margin: -6px 0;
		padding: 6px 0;
		border: 0;
		border-radius: 4px;
		background: transparent;
		color: inherit;
		font: inherit;
		cursor: pointer;
	}
	th button:hover {
		color: var(--ink);
	}
	/* A small triangle: pointing up for ascending, down for descending. */
	.arrow {
		flex: none;
		width: 0;
		height: 0;
		margin: 0 4px;
		border-left: 4px solid transparent;
		border-right: 4px solid transparent;
		border-bottom: 6px solid var(--action);
		visibility: hidden;
	}
	.arrow.shown {
		visibility: visible;
	}
	.arrow.descending {
		transform: rotate(180deg);
	}
	td {
		height: 56px;
		padding: 6px var(--space-3);
		background: var(--surface);
		border-bottom: 1px solid var(--line);
		vertical-align: middle;
	}
	tbody tr:last-child td {
		border-bottom: 0;
	}
	/* Every second row is a shade apart (colours in base.css). */
	tbody tr:nth-child(even) td {
		background: var(--row-alternate);
	}
	/* The team the visitor came from (see highlightedCarNumber). The tint is
	   see-through, so it is laid over the row's normal background. */
	tbody tr.highlighted td {
		background: linear-gradient(var(--action-soft), var(--action-soft)), var(--surface);
	}
	tbody tr.highlighted td.position {
		box-shadow: inset 3px 0 0 var(--action);
	}
	/* Helps the eye follow a long row from the team to its numbers. */
	tbody tr:hover td {
		background: var(--row-hover);
	}
	.numeric {
		text-align: right;
	}
	td.position {
		color: var(--ink-muted);
		font: 700 20px/24px var(--font-display);
	}
	/* Podium places. The colours are defined per theme in base.css. */
	/* A short bar under the number, so silver is not mistaken for the grey
	   of the other positions. */
	td.position:is(.gold, .silver, .bronze) .place {
		padding-bottom: 1px;
		border-bottom: 3px solid currentColor;
	}
	td.position.gold {
		color: var(--podium-gold);
	}
	td.position.silver {
		color: var(--podium-silver);
	}
	td.position.bronze {
		color: var(--podium-bronze);
	}
	.plate {
		padding-left: 0;
		padding-right: var(--space-2);
	}
	td.ranking {
		font-weight: 600;
		font-size: 16px;
	}
	/* While the table scrolls sideways, position and car number stay put. */
	:global(.scrolls) .stays-put {
		position: sticky;
		z-index: 2;
	}
	:global(.scrolls) .position.stays-put {
		left: 0;
	}
	:global(.scrolls) .plate.stays-put {
		/* Must equal POSITION_COLUMN_WIDTH in columnWidths.ts. */
		left: 52px;
		/* A line on the right edge shows where the fixed part ends. */
		box-shadow: 1px 0 0 var(--line-strong);
	}
	:global(.scrolls) th.stays-put {
		z-index: 3;
	}
</style>
