<!-- /gestao/voluntarios/selecao?prog=BAJA&rodada=12: the steps of a selection, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import RoundScreen from '#lib/screens/gestao/voluntarios/RoundScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Seleção">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Seleção" {program} isStep={false}>
			{#snippet children(round: RoundHead)}<RoundScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
