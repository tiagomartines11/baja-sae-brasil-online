<!-- /gestao/voluntarios/selecao/alocacao?prog=BAJA&rodada=12: the whole event at once, activities by days. &dia= is the day on a phone. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import MapScreen from '#lib/screens/gestao/voluntarios/MapScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<MapScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
