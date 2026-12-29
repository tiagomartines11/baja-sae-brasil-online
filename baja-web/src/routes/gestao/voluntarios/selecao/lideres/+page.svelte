<!-- /gestao/voluntarios/selecao/lideres?prog=BAJA&rodada=12: who leads each activity. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import LeadersScreen from '#lib/screens/gestao/voluntarios/LeadersScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Quem lidera cada atividade" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Quem lidera cada atividade" {program}>
			{#snippet children(round: RoundHead)}<LeadersScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
