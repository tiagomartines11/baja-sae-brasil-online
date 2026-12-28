<!--
	What is beside a car in a match: a tick, the races it won, "W.O." or a dash.
	Screen readers get words instead of signs. The space it takes is the same
	for all of them, so nothing moves when the result arrives.
-->
<script lang="ts">
	import type { MatchResult, Outcome } from '#lib/screens/resultados/bracket.ts';

	let { result, outcome }: { result: MatchResult; outcome: Outcome } = $props();

	const spoken = $derived.by(() => {
		const words = [];
		if (result.kind === 'wins') words.push(result.wins === 1 ? '1 vitória' : `${result.wins} vitórias`);
		if (result.kind === 'walkover') words.push('passou direto');
		else if (outcome === 'winner') words.push('venceu');
		else if (outcome === 'loser') words.push('perdeu');
		return words.join(', ');
	});
</script>

<span class="result" class:won={outcome === 'winner'} class:wide={result.kind === 'walkover'}>
	<span aria-hidden="true">
		{#if result.kind === 'tick'}
			<svg viewBox="0 0 14 14"><path d="M2 7.5 5.5 11 12 3" /></svg>
		{:else if result.kind === 'wins'}{result.wins}
		{:else if result.kind === 'walkover'}W.O.
		{:else if result.kind === 'dash'}–{/if}
	</span>
	{#if spoken}<span class="visually-hidden">, {spoken}</span>{/if}
</span>

<style>
	.result {
		position: relative;
		flex: none;
		width: 14px;
		color: var(--ink-muted);
		font: 700 18px/18px var(--font-display);
		font-variant-numeric: tabular-nums;
		text-align: center;
	}
	.won {
		color: var(--ok);
	}
	.wide {
		width: auto;
		font-size: 15px;
	}
	svg {
		display: block;
		width: 13px;
		height: 18px;
		margin: auto;
		fill: none;
		stroke: currentColor;
		stroke-width: 2.4;
	}
</style>
