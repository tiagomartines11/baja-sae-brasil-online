<!-- /gestao/voluntarios/selecao/pendencias?prog=BAJA&rodada=12: what those with a place still have to do, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import ItemsScreen from '#lib/screens/gestao/voluntarios/ItemsScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Pendências">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Pendências" {program}>
			{#snippet children(round: RoundHead)}<ItemsScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
