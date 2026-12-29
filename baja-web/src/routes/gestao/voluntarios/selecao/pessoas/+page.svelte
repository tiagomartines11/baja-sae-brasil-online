<!-- /gestao/voluntarios/selecao/pessoas?prog=BAJA&rodada=12: everybody of a round, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import RoundPeopleScreen from '#lib/screens/gestao/voluntarios/RoundPeopleScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Pessoas da rodada">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Pessoas da rodada" {program}>
			{#snippet children(round: RoundHead)}<RoundPeopleScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
