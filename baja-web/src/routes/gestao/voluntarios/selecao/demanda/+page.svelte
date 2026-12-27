<!-- /gestao/voluntarios/selecao/demanda?prog=BAJA&rodada=12: how many people each day, and for what. -->
<script lang="ts">
	import DemandScreen from '#lib/screens/gestao/voluntarios/DemandScreen.svelte';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import { roundAddress, type RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Demanda">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Demanda" {program}>
			{#snippet children(round: RoundHead)}
				<DemandScreen program={program.id} round={round.id}>
					{#snippet links()}<p><a href={roundAddress(program.id, round.id, 'lideres')}>Quem lidera cada atividade</a></p>{/snippet}
				</DemandScreen>
			{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>

<style>
	a {
		display: inline-block;
		padding: 10px 0;
		color: var(--link);
	}
</style>
