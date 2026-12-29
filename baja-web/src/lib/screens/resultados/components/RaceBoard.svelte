<!--
	The live endurance race: the race clock and every car's laps and status.
	Like ResultsTable, every column always shows; when they do not fit, the
	table scrolls sideways and position and car number stay in place.

	A press on a header sorts by it. This component only reports the choice
	(onsort): ResultsScreen puts the cars in order, and keeps them in place while
	the numbers change.
-->
<script lang="ts">
	import type { RaceCar } from '#lib/api/types.ts';
	import { cleanName, formatLapTime, formatPosition, formatRaceClock } from '#lib/screens/resultados/formatting.ts';
	import { carStatusLabel, raceStateLabel } from '#lib/screens/resultados/labels.ts';
	import { teamColumnMinWidth } from '#lib/screens/resultados/columnWidths.ts';
	import { currentRaceTimeMs, type ClockReading } from '#lib/screens/resultados/raceClock.ts';
	import Plate from './Plate.svelte';
	import type { ColumnSort } from '#lib/components/columnSort.ts';
	import ColumnSortHeader from '#lib/components/ColumnSortHeader.svelte';
	import SidewaysScroller from '#lib/components/SidewaysScroller.svelte';
	import TableHints from './TableHints.svelte';
	import TeamCell from './TeamCell.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';

	let {
		clockReading,
		cars,
		isSimulation,
		availableWidth,
		sort,
		onsort,
		teamAddressFor
	}: {
		clockReading: ClockReading;
		/** Already in the order to draw them. */
		cars: RaceCar[];
		isSimulation: boolean;
		/** Width in pixels of the space the board sits in, measured by the page. */
		availableWidth: number;
		sort: ColumnSort;
		onsort: (next: ColumnSort) => void;
		/** Address of the page with all the results of a team. */
		teamAddressFor: (carNumber: number) => string;
	} = $props();

	// Column widths in pixels. They must match the <col> elements below.
	const FIXED_COLUMNS_WIDTH = 64 + 66 + 88 + 128 + 128 + 160;
	const requiredWidth = $derived(FIXED_COLUMNS_WIDTH + teamColumnMinWidth(availableWidth));
	/** True when the columns do not fit: the table then scrolls sideways. */
	/** The frame around the table has a 1px border on each side, which the table cannot use. */
	const usableWidth = $derived(availableWidth - 2);
	const scrollsSideways = $derived(requiredWidth > usableWidth);
	/** The board does not stretch across a very wide screen: rows would be hard to follow. */
	const MOST_WIDTH = 1100;

	// The clock on screen advances every second between answers from the API.
	let nowMs = $state(Date.now());
	$effect(() => {
		const ticker = setInterval(() => (nowMs = Date.now()), 1000);
		return () => clearInterval(ticker);
	});

	const raceTimeMs = $derived(currentRaceTimeMs(clockReading, nowMs));
	const stateLabel = $derived(raceStateLabel(clockReading.state));
</script>

<div class="clock-row">
	<div>
		<div class="clock-label">Tempo de prova</div>
		<!-- A placeholder of the same width keeps the layout still before the start. -->
		<div class="clock">{raceTimeMs === null ? '--:--:--' : formatRaceClock(raceTimeMs)}</div>
	</div>
	<div class="flags">
		{#if isSimulation}<StatusFlag kind="warn" text="Simulação de teste" />{/if}
		<StatusFlag kind={stateLabel.kind} text={stateLabel.text} />
	</div>
</div>

<TableHints {scrollsSideways} />

<SidewaysScroller scrolls={scrollsSideways} label="Carros na prova">
	{#if cars.length === 0}
		<p class="empty">Nenhuma passagem registrada. Os carros aparecem aqui quando a contagem de voltas começar.</p>
	{:else}
		<table style:width="{scrollsSideways ? requiredWidth : Math.min(usableWidth, MOST_WIDTH)}px">
			<colgroup>
				<col style="width: 64px" />
				<col style="width: 66px" />
				<col />
				<col style="width: 88px" />
				<col style="width: 128px" />
				<col style="width: 128px" />
				<col style="width: 160px" />
			</colgroup>
			<thead>
				<tr>
					<ColumnSortHeader column="position" label="Pos." class="position stays-put" {sort} {onsort} />
					<ColumnSortHeader column="number" label="Nº" class="plate stays-put" {sort} {onsort} />
					<ColumnSortHeader column="team" label="Equipe" {sort} {onsort} />
					<ColumnSortHeader column="laps" label="Voltas" numeric {sort} {onsort} />
					<ColumnSortHeader column="last" label="Última volta" numeric {sort} {onsort} />
					<ColumnSortHeader column="best" label="Melhor volta" numeric {sort} {onsort} />
					<ColumnSortHeader column="status" label="Situação" {sort} {onsort} />
				</tr>
			</thead>
			<tbody>
				{#each cars as car (car.number)}
					{@const statusLabel = carStatusLabel(car.status)}
					<tr>
						<td class="position stays-put">{formatPosition(car.position)}</td>
						<td class="plate stays-put"><Plate carNumber={car.number} /></td>
						<td>
							<TeamCell
								carNumber={car.number}
								teamName={cleanName(car.team)}
								schoolName={cleanName(car.school)}
								resultsAddress={teamAddressFor(car.number)}
							/>
						</td>
						<td class="numeric laps">{car.laps}</td>
						<td class="numeric">{formatLapTime(car.last_lap_ms)}</td>
						<td class="numeric">{formatLapTime(car.best_lap_ms)}</td>
						<td><StatusFlag kind={statusLabel.kind} text={statusLabel.text} /></td>
					</tr>
				{/each}
			</tbody>
		</table>
	{/if}
</SidewaysScroller>

<style>
	.clock-row {
		display: flex;
		align-items: flex-end;
		justify-content: space-between;
		gap: var(--space-4);
		margin-bottom: var(--space-4);
	}
	.clock-label {
		color: var(--ink-muted);
		font: 600 13px/16px var(--font-data);
	}
	.clock {
		font: 700 56px/56px var(--font-display);
		font-variant-numeric: tabular-nums;
	}
	.flags {
		display: flex;
		flex-wrap: wrap;
		justify-content: flex-end;
		gap: var(--space-2);
	}
	.empty {
		padding: var(--space-6);
		color: var(--ink-muted);
	}
	table {
		border-collapse: separate;
		border-spacing: 0;
		/* Fixed column widths: a lap count growing from 9 to 10 moves nothing. */
		table-layout: fixed;
		font: 500 15px/20px var(--font-data);
		font-variant-numeric: tabular-nums;
	}
	/* The headers are another component's: ":global" reaches them there. */
	thead {
		--header-side: var(--space-3);
	}
	thead :global(th) {
		position: sticky;
		top: 0;
		z-index: 1;
		background: var(--surface-sunken);
		border-bottom: 1px solid var(--line);
	}
	thead :global(th.plate) {
		--header-side: 0px;
	}
	td {
		height: 56px;
		padding: 6px var(--space-3);
		background: var(--surface);
		border-bottom: 1px solid var(--line);
	}
	tbody tr:last-child td {
		border-bottom: 0;
	}
	/* Every second row is a shade apart (colours in base.css). */
	tbody tr:nth-child(even) td {
		background: var(--row-alternate);
	}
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
	td.plate {
		padding-left: 0;
		padding-right: var(--space-2);
	}
	.laps {
		font-weight: 600;
		font-size: 16px;
	}

	/* While the table scrolls sideways, position and car number stay put. */
	:global(.scrolls) tr :global(.stays-put) {
		position: sticky;
		z-index: 2;
	}
	:global(.scrolls) tr :global(.position.stays-put) {
		left: 0;
	}
	:global(.scrolls) tr :global(.plate.stays-put) {
		left: 64px;
		box-shadow: 1px 0 0 var(--line-strong);
	}
	:global(.scrolls) tr :global(th.stays-put) {
		z-index: 3;
	}
</style>
