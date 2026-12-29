<!--
	A car in a tournament: its plate, team and school. The plate says how the
	match went: green for the winner, dull for the loser. (A tick or the races
	won say it too: see MatchResult.svelte.)

	Names too long for their place are cut with "…"; pressing the car shows them
	whole, in MarkedCar.svelte.
-->
<script lang="ts">
	import type { BracketCar, Outcome } from '#lib/screens/resultados/bracket.ts';

	let {
		car,
		outcome = 'undecided',
		schoolBelow = false,
		alignRight = false
	}: {
		car: BracketCar;
		outcome?: Outcome;
		/** The school under the team, instead of beside it, where the page is narrow. */
		schoolBelow?: boolean;
		/** For the car on the right side of a match: the plate at the right end. */
		alignRight?: boolean;
	} = $props();
</script>

<span class="car {outcome}" class:right={alignRight}>
	<span class="plate">{car.carNumber}</span>
	<span class="names" class:schoolBelow>
		<span class="team">{car.teamName}</span>
		<span class="school">{car.schoolName}</span>
	</span>
</span>

<style>
	.car {
		display: flex;
		flex: 1;
		align-items: center;
		gap: 6px;
		min-width: 0;
	}
	.plate {
		display: grid;
		flex: none;
		place-items: center;
		min-width: 30px;
		height: 22px;
		padding: 0 3px;
		border-radius: var(--radius-plate);
		background: var(--plate);
		color: var(--on-plate);
		font: 700 17px/1 var(--font-display);
		font-variant-numeric: tabular-nums;
	}
	.names {
		display: flex;
		flex: 1;
		align-items: baseline;
		gap: 5px;
		min-width: 0;
	}
	.team,
	.school {
		overflow: hidden;
		min-width: 0;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.team {
		color: var(--ink);
		font: 600 15px/18px var(--font-data);
	}
	.school {
		color: var(--ink-muted);
		font: 500 12px/14px var(--font-data);
	}

	.right {
		flex-direction: row-reverse;
		text-align: right;
	}
	.right .names {
		justify-content: flex-end;
	}

	/* Follows the width of the board (its container), not of the window. */
	@container bracket (max-width: 559.9px) {
		.schoolBelow {
			display: grid;
			gap: 0;
		}
	}

	.winner .plate {
		background: var(--ok);
		color: var(--bg);
	}
	.loser .plate {
		background: var(--surface-sunken);
		color: var(--ink-muted);
	}
	.loser .team,
	.loser .school {
		color: var(--ink-faint);
	}
	/* On the marked car's tint, the faint colour would be too hard to read. */
	:global(.marked) .loser .team,
	:global(.marked) .loser .school {
		color: var(--ink-muted);
	}
</style>
