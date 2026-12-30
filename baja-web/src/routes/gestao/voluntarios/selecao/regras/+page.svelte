<!-- /gestao/voluntarios/selecao/regras?prog=BAJA&rodada=12: who may take part, and who goes first. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import RulesScreen from '#lib/screens/gestao/voluntarios/RulesScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Regras da rodada" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Regras da rodada" {program}>
			{#snippet children(round: RoundHead)}<RulesScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
