<!--
	One team's matches in a tournament, for the team page: a line for each, with
	the round, whether it won, who it raced against and, in a "Melhor de 3", the
	races each one won.
-->
<script lang="ts">
	import type { TeamTournament } from '#lib/screens/resultados/bracket.ts';
	import BracketCarName from './BracketCarName.svelte';

	let { tournament }: { tournament: TeamTournament } = $props();

	const OUTCOMES = {
		winner: { sign: '✓', words: 'Venceu' },
		loser: { sign: '×', words: 'Perdeu' },
		undecided: { sign: '–', words: 'A disputar' }
	};
</script>

{#if tournament.placing}<p class="placing">{tournament.placing}</p>{/if}
<ol>
	{#each tournament.matches as match (match.matchId)}
		<li>
			<span class="round">{match.roundName}</span>
			<span class="outcome {match.outcome}">
				<span aria-hidden="true">{OUTCOMES[match.outcome].sign}</span>
				<span class="visually-hidden">{OUTCOMES[match.outcome].words}</span>
			</span>
			{#if match.opponent.kind === 'car'}
				<BracketCarName car={match.opponent.car} />
			{:else}
				<span class="nobody">{match.opponent.kind === 'bye' ? 'Passou direto' : match.opponent.text}</span>
			{/if}
			<span class="score">{match.score ?? ''}</span>
		</li>
	{/each}
</ol>

<style>
	.placing {
		padding-top: var(--space-1);
		font: 700 20px/24px var(--font-display);
	}
	ol {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		grid-template-columns: 72px 16px minmax(0, 1fr) 36px;
		align-items: center;
		gap: var(--space-2);
		max-width: 480px;
		min-height: 32px;
		font: 500 14px/18px var(--font-data);
	}
	.round,
	.nobody {
		color: var(--ink-muted);
	}
	.outcome {
		position: relative;
		color: var(--ink-muted);
		font-weight: 600;
		text-align: center;
	}
	.winner {
		color: var(--ok);
	}
	.score {
		font-variant-numeric: tabular-nums;
		text-align: right;
		white-space: nowrap;
	}
</style>
