<!--
	The live endurance race: the race clock and every car's laps and status.
	Like ResultsTable, every column always shows; when they do not fit, the
	table scrolls sideways and position and car number stay in place.

	It does not sort: the order of the cars is the race itself, and it changes with
	every lap.
-->
<script lang="ts">
	import type { RaceCar } from '#lib/api/types.ts';
	import { cleanName, formatLapTime, formatPosition, formatRaceClock } from '#lib/screens/resultados/formatting.ts';
	import { carStatusLabel, raceStateLabel } from '#lib/screens/resultados/labels.ts';
	import { teamColumnMinWidth } from '#lib/screens/resultados/columnWidths.ts';
	import { currentRaceTimeMs, type ClockReading } from '#lib/screens/resultados/raceClock.ts';
	import Plate from './Plate.svelte';
	import SidewaysScroller from '#lib/components/SidewaysScroller.svelte';
	import TableHints from './TableHints.svelte';
	import TeamCell from './TeamCell.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';

	let {
		clockReading,
		cars,
		isSimulation,
		availableWidth,
		teamAddressFor
	}: {
		clockReading: ClockReading;
		/** Already in the order to draw them. */
		cars: RaceCar[];
		isSimulation: boolean;
		/** Width in pixels of the space the board sits in, measured by the page. */
		availableWidth: number;
		/** Address of the page with all the results of a team. */
		teamAddressFor: (carNumber: number) => string;
	} = $props();

	// Column widths in pixels. They must match the <col> elements below.
	const FIXED_COLUMNS_WIDTH = 52 + 66 + 84 + 116 + 116 + 160;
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
				<col style="width: 52px" />
				<col style="width: 66px" />
				<col />
				<col style="width: 84px" />
				<col style="width: 116px" />
				<col style="width: 116px" />
				<col style="width: 160px" />
			</colgroup>
			<thead>
				<tr>
					<th class="position stays-put">Pos.</th>
					<th class="plate stays-put">Nº</th>
					<th>Equipe</th>
					<th class="numeric">Voltas</th>
					<th class="numeric">Última volta</th>
					<th class="numeric">Melhor volta</th>
					<th>Situação</th>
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
	.plate {
		padding-left: 0;
		padding-right: var(--space-2);
	}
	.laps {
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
		left: 52px;
		box-shadow: 1px 0 0 var(--line-strong);
	}
	:global(.scrolls) th.stays-put {
		z-index: 3;
	}
</style>
