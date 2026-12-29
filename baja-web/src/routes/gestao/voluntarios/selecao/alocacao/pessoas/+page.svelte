<!-- /gestao/voluntarios/selecao/alocacao/pessoas?prog=BAJA&rodada=12: a row for each person and a column for each day, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import AllocationPeopleScreen from '#lib/screens/gestao/voluntarios/AllocationPeopleScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<AllocationPeopleScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
