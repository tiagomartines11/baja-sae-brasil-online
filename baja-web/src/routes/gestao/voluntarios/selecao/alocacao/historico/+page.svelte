<!-- /gestao/voluntarios/selecao/alocacao/historico?prog=BAJA&rodada=12: after the event, what each person did goes into their history. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import AllocationHistoryScreen from '#lib/screens/gestao/voluntarios/AllocationHistoryScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<AllocationHistoryScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
