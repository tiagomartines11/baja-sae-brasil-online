<!-- /gestao/voluntarios/selecao/resultado?prog=BAJA&rodada=12: who gets a place, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import SelectionScreen from '#lib/screens/gestao/voluntarios/SelectionScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Seleção">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Seleção" {program}>
			{#snippet children(round: RoundHead)}<SelectionScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
