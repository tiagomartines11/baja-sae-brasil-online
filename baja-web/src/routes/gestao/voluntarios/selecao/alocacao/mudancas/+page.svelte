<!-- /gestao/voluntarios/selecao/alocacao/mudancas?prog=BAJA&rodada=12: who changed the allocation, whom and when. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import AllocationChangesScreen from '#lib/screens/gestao/voluntarios/AllocationChangesScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<AllocationChangesScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
