<!--
	One round of a tournament as a dense list: a line for each match, with the
	two cars facing each other and the result in the middle, like a football
	score. Where there is room, two columns, read down the left one first.

	Cars that went through without an opponent come after the matches, in a list
	that opens when pressed: in a first round they may be almost all of them.
-->
<script lang="ts">
	import type { BracketRound, BracketSlot } from '#lib/screens/resultados/bracket.ts';
	import BracketCarName from './BracketCarName.svelte';
	import MatchResult from './MatchResult.svelte';

	let {
		round,
		markedCar,
		onPress,
		anchor
	}: {
		round: BracketRound;
		markedCar: number | null;
		onPress: (carNumber: number, event: MouseEvent) => void;
		/** The id of the title, for the links at the top. */
		anchor: string;
	} = $props();

	const rowsPerColumn = $derived(Math.ceil(round.matches.length / 2));
	const passedCount = $derived(round.passedDirectly.length);
</script>

{#snippet side(slot: BracketSlot, isRight: boolean)}
	{#if slot.kind === 'car'}
		<button
			type="button"
			class="side"
			class:right={isRight}
			class:marked={slot.car.carNumber === markedCar}
			aria-pressed={slot.car.carNumber === markedCar}
			onclick={(event) => onPress(slot.car.carNumber, event)}
		>
			<BracketCarName car={slot.car} outcome={slot.outcome} schoolBelow alignRight={isRight} />
			<!-- The result is drawn in the middle of the line, outside the button;
			     here it is only for screen readers, together with the car's name. -->
			<span class="visually-hidden"><MatchResult result={slot.result} outcome={slot.outcome} /></span>
		</button>
	{:else}
		<span class="side open" class:right={isRight}>{slot.kind === 'bye' ? 'Sem adversário' : slot.text}</span>
	{/if}
{/snippet}

{#snippet result(slot: BracketSlot)}
	<span class="result">
		{#if slot.kind === 'car'}<MatchResult result={slot.result} outcome={slot.outcome} />{/if}
	</span>
{/snippet}

<section>
	<h3 id={anchor}>{round.title}</h3>
	{#if round.matches.length > 0}
		<ol class="matches" style="--rows: {rowsPerColumn}">
			{#each round.matches as match (match.matchId)}
				<li class="match">
					<span class="position"><span class="visually-hidden">Disputa </span>{match.position}</span>
					{@render side(match.slots[0], false)}
					<span class="middle" aria-hidden="true">
						{@render result(match.slots[0])}
						<span class="against">×</span>
						{@render result(match.slots[1])}
						<span class="position-below">nº {match.position}</span>
					</span>
					{@render side(match.slots[1], true)}
				</li>
			{/each}
		</ol>
	{/if}
	{#if passedCount > 0}
		<details>
			<summary>{passedCount === 1 ? '1 carro passou direto' : `${passedCount} carros passaram direto`}</summary>
			<ul>
				{#each round.passedDirectly as car (car.carNumber)}
					<li>
						<button
							type="button"
							class="passed"
							class:marked={car.carNumber === markedCar}
							aria-pressed={car.carNumber === markedCar}
							onclick={(event) => onPress(car.carNumber, event)}
						>
							<BracketCarName {car} schoolBelow />
						</button>
					</li>
				{/each}
			</ul>
		</details>
	{/if}
</section>

<style>
	section {
		margin-top: var(--space-6);
	}
	h3 {
		margin: 0 0 var(--space-1);
		font: 600 17px/24px var(--font-data);
		scroll-margin-top: var(--space-2);
	}
	ol,
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.matches {
		display: grid;
		grid-template-columns: minmax(0, 1fr);
		gap: 4px;
	}
	.match {
		position: relative;
		display: grid;
		grid-template-columns: minmax(0, 1fr) 44px minmax(0, 1fr);
		height: 44px;
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	button {
		min-width: 0;
		border: 0;
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink);
		text-align: left;
		cursor: pointer;
	}
	button:hover {
		background: var(--row-hover);
	}
	button:focus-visible {
		outline-offset: -2px;
	}
	button.marked {
		background: var(--action-soft);
		box-shadow: inset 0 0 0 2px var(--action);
	}
	.side {
		position: relative;
		display: flex;
		align-items: center;
		min-width: 0;
		padding: 0 0 0 6px;
	}
	.side.right {
		justify-content: flex-end;
		padding: 0 6px 0 0;
		text-align: right;
	}
	.open {
		color: var(--ink-muted);
		font: 500 13px/15px var(--font-data);
	}

	.middle {
		display: grid;
		grid-template-columns: 14px 14px 14px;
		align-content: center;
		align-items: center;
		justify-content: center;
		text-align: center;
	}
	.result {
		display: grid;
		justify-content: center;
		min-width: 0;
		height: 18px;
	}
	.against {
		color: var(--ink-faint);
		font: 500 14px/18px var(--font-data);
	}
	.position,
	.position-below {
		color: var(--ink-faint);
		font: 500 12px/13px var(--font-data);
		font-variant-numeric: tabular-nums;
	}
	.position-below {
		grid-column: 1 / -1;
		white-space: nowrap;
	}
	/* On a narrow page the number is under the "×"; this one is for screen readers. */
	.position {
		position: absolute;
		overflow: hidden;
		width: 1px;
		height: 1px;
		clip-path: inset(50%);
	}

	details {
		margin-top: 4px;
	}
	summary {
		min-height: 44px;
		padding: 0 var(--space-3);
		border: 1px dashed var(--line-strong);
		border-radius: var(--radius-control);
		color: var(--ink-muted);
		font: 600 15px/42px var(--font-data);
		cursor: pointer;
	}
	summary:hover {
		color: var(--ink);
	}
	ul {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: 4px;
		margin-top: 4px;
	}
	.passed {
		display: flex;
		align-items: center;
		width: 100%;
		height: 40px;
		padding: 0 6px;
		background: var(--surface);
	}

	/* The widths are of the tournament's area (its container), not of the
	   window: on a computer the menu at the side takes part of it. */
	@container bracket (min-width: 560px) {
		.match {
			grid-template-columns: 26px minmax(0, 1fr) 60px minmax(0, 1fr);
			height: 36px;
		}
		.position {
			position: static;
			align-self: center;
			width: auto;
			height: auto;
			clip-path: none;
			text-align: center;
		}
		.position-below {
			display: none;
		}
		ul {
			grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
		}
		.passed {
			height: 36px;
		}
	}
	@container bracket (min-width: 900px) {
		.matches {
			grid-auto-flow: column;
			grid-template-columns: repeat(2, minmax(0, 1fr));
			grid-template-rows: repeat(var(--rows), 36px);
			column-gap: var(--space-4);
		}
	}
</style>
