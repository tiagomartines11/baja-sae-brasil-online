<!-- /gestao/voluntarios/selecao/pedidos?prog=BAJA&rodada=12: the people head judges asked for. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import RequestsScreen from '#lib/screens/gestao/voluntarios/RequestsScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Pedidos de chefes" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Pedidos de chefes" {program}>
			{#snippet children(round: RoundHead)}<RequestsScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
