<!--
	The last rounds of a tournament as a tree: a column for each round, lines
	from each match to the next, and the match for third place at the foot.

	Where everything goes is worked out in bracketTree.ts. The lines are only
	decoration: a screen reader reads the rounds as lists, in order. Where the
	tree does not fit it slides sideways in its own frame.
-->
<script lang="ts">
	import type { BracketMatch, BracketRound } from '#lib/screens/resultados/bracket.ts';
	import { layOutTree, type PlacedMatch } from '#lib/screens/resultados/bracketTree.ts';
	import SidewaysScroller from '#lib/components/SidewaysScroller.svelte';
	import BracketCarName from './BracketCarName.svelte';
	import MatchResult from './MatchResult.svelte';

	let {
		rounds,
		thirdPlace,
		availableWidth,
		markedCar,
		onPress,
		anchorFor
	}: {
		rounds: BracketRound[];
		thirdPlace: BracketRound | null;
		availableWidth: number;
		markedCar: number | null;
		onPress: (carNumber: number, event: MouseEvent) => void;
		/** The id of a round's title, for the links at the top. */
		anchorFor: (round: number) => string;
	} = $props();

	/** The frame's border, on both sides. */
	const BORDERS = 2;
	const room = $derived(availableWidth - BORDERS);
	const layout = $derived(layOutTree(rounds.map(({ matches }) => matches.length), thirdPlace !== null, room));

	const winnerOfLine = (line: { columnIndex: number; matchIndex: number }) => rounds[line.columnIndex].matches[line.matchIndex].winner;
</script>

{#snippet matchBox(match: BracketMatch, place: PlacedMatch)}
	<li class="match" style="left: {place.left}px; top: {place.top}px; width: {layout.columnWidth}px">
		{#each match.slots as slot, side (side)}
			{#if slot.kind === 'car'}
				<button
					type="button"
					class="slot"
					class:marked={slot.car.carNumber === markedCar}
					aria-pressed={slot.car.carNumber === markedCar}
					onclick={(event) => onPress(slot.car.carNumber, event)}
				>
					<BracketCarName car={slot.car} outcome={slot.outcome} />
					<MatchResult result={slot.result} outcome={slot.outcome} />
				</button>
			{:else if slot.kind === 'bye'}
				<span class="slot"><span class="nobody">Sem adversário</span></span>
			{:else}
				<span class="slot open">{slot.text}</span>
			{/if}
		{/each}
	</li>
{/snippet}

<SidewaysScroller scrolls={layout.width > room} label="Chave, das {rounds[0].title} à final">
	<div class="tree" style="width: {layout.width}px; height: {layout.height}px">
		<svg width={layout.width} height={layout.height} aria-hidden="true">
			{#each layout.lines as line (line.path)}
				<path d={line.path} />
			{/each}
			<!-- The marked car's way again, over the others: a line crossed by a later one would look cut. -->
			{#each layout.lines as line (line.path)}
				{#if markedCar !== null && winnerOfLine(line) === markedCar}<path class="marked-way" d={line.path} />{/if}
			{/each}
		</svg>
		{#each rounds as round, columnIndex (round.round)}
			{@const column = layout.columns[columnIndex]}
			<h3 id={anchorFor(round.round)} style="left: {column.left}px; top: 6px; width: {layout.columnWidth}px">{round.title}</h3>
			<ol>
				{#each round.matches as match, index (match.matchId)}{@render matchBox(match, column.matches[index])}{/each}
			</ol>
		{/each}
		{#if thirdPlace && layout.thirdPlace}
			<h3 style="left: {layout.thirdPlace.left}px; top: {layout.thirdPlace.titleTop}px; width: {layout.columnWidth}px">{thirdPlace.title}</h3>
			<ol>
				{#each thirdPlace.matches as match (match.matchId)}{@render matchBox(match, layout.thirdPlace)}{/each}
			</ol>
		{/if}
	</div>
</SidewaysScroller>

<style>
	.tree {
		position: relative;
		background: var(--surface-sunken);
	}
	svg {
		position: absolute;
		inset: 0;
		fill: none;
		stroke: var(--line-strong);
		stroke-width: 1.5;
	}
	.marked-way {
		stroke: var(--action);
		stroke-width: 3;
	}
	h3 {
		position: absolute;
		margin: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
		font: 600 17px/24px var(--font-data);
		scroll-margin: var(--space-3);
	}
	ol {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.match {
		position: absolute;
		display: grid;
		grid-template-columns: minmax(0, 1fr);
		grid-template-rows: 30px 30px;
		gap: 1px;
	}
	.slot {
		display: flex;
		align-items: center;
		gap: 6px;
		padding: 0 6px;
		border: 0;
		background: var(--surface);
		color: var(--ink);
		text-align: left;
	}
	.slot:first-child {
		border-radius: var(--radius-control) var(--radius-control) 0 0;
	}
	.slot:last-child {
		border-radius: 0 0 var(--radius-control) var(--radius-control);
	}
	button.slot {
		cursor: pointer;
	}
	button.slot:hover {
		background: var(--row-hover);
	}
	button.slot:focus-visible {
		/* Inside, where the match beside it cannot cover it. */
		outline-offset: -2px;
	}
	.marked {
		/* Over the surface, so that the line behind the box does not show through. */
		background: linear-gradient(var(--action-soft), var(--action-soft)) var(--surface);
		box-shadow: inset 0 0 0 2px var(--action);
	}
	.open,
	.nobody {
		color: var(--ink-muted);
		font: 500 13px/16px var(--font-data);
	}
	/* Dashed, so that it never looks like a car. */
	.nobody {
		padding: 1px 8px;
		border: 1px dashed var(--line-strong);
		border-radius: var(--radius-plate);
	}
</style>
