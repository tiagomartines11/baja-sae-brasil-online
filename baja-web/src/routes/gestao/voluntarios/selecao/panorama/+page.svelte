<!-- /gestao/voluntarios/selecao/panorama?prog=BAJA&rodada=12: the last run of the selection in numbers, to read. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import SelectionOverviewScreen from '#lib/screens/gestao/voluntarios/SelectionOverviewScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Seleção em números">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Seleção em números" {program}>
			{#snippet children(round: RoundHead)}<SelectionOverviewScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
