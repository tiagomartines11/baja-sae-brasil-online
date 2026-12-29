<!-- /gestao/voluntarios/selecao/alocacao?prog=BAJA&rodada=12: who works where on each day, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import AllocationScreen from '#lib/screens/gestao/voluntarios/AllocationScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<AllocationScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
