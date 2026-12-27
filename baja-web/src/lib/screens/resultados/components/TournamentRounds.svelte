<!--
	A tournament bracket, as a list of rounds with their matches.
	(A drawn bracket with connecting lines can replace this later; the list
	works on any screen width.)
-->
<script lang="ts">
	import type { TournamentAnswer, TournamentSlot } from '#lib/api/types.ts';
	import { cleanName } from '#lib/screens/resultados/formatting.ts';
	import Plate from './Plate.svelte';

	let { rounds }: { rounds: TournamentAnswer['rounds'] } = $props();

	function slotText(slot: TournamentSlot): string {
		if (slot.type === 'bye') return 'Sem adversário';
		if (slot.type === 'pending') return 'A definir';
		return 'Indefinido';
	}
</script>

{#each rounds as round (round.round)}
	<section>
		<h2>{round.name}</h2>
		<div class="matches">
			{#each round.matches as match (match.match_id)}
				<div class="match">
					{#each match.slots as slot, slotIndex (slotIndex)}
						{@const isWinner = slot.team !== undefined && slot.team.number === match.winner}
						<div class="slot" class:winner={isWinner}>
							{#if slot.team}
								<Plate carNumber={slot.team.number} />
								<span class="name">{cleanName(slot.team.short_name)}</span>
								{#if match.best_of !== null && slot.wins != null}<span class="wins">{slot.wins}</span>{/if}
								{#if isWinner}<span class="visually-hidden">vencedor</span>{/if}
							{:else}
								<span class="nobody">{slotText(slot)}</span>
							{/if}
						</div>
					{/each}
				</div>
			{/each}
		</div>
	</section>
{/each}

<style>
	section + section {
		margin-top: var(--space-8);
	}
	h2 {
		margin-bottom: var(--space-3);
		font: 600 22px/28px var(--font-data);
	}
	.matches {
		display: grid;
		grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
		gap: var(--space-3);
	}
	.match {
		background: var(--surface);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		overflow: clip;
	}
	.slot {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		height: 48px;
		padding: 0 var(--space-3);
		color: var(--ink-muted);
		font: 500 16px/20px var(--font-data);
	}
	.slot + .slot {
		border-top: 1px solid var(--line);
	}
	.name {
		flex: 1;
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.winner {
		background: var(--action-soft);
		color: var(--ink);
		font-weight: 600;
	}
	.wins {
		font: 700 20px/24px var(--font-display);
	}
	.nobody {
		color: var(--ink-faint);
	}
</style>
