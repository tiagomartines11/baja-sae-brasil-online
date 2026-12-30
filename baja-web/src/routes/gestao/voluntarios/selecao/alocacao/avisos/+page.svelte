<!-- /gestao/voluntarios/selecao/alocacao/avisos?prog=BAJA&rodada=12: who was told about their places, and what they answered, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import AllocationMessagesScreen from '#lib/screens/gestao/voluntarios/AllocationMessagesScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<AllocationMessagesScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
