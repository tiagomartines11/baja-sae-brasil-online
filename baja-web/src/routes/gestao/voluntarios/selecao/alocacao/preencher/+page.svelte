<!-- /gestao/voluntarios/selecao/alocacao/preencher?prog=BAJA&rodada=12: people for the empty places, and whoever has nothing on a day, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import AllocationFillScreen from '#lib/screens/gestao/voluntarios/AllocationFillScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<AllocationFillScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
