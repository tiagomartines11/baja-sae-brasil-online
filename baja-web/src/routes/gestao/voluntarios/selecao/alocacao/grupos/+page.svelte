<!-- /gestao/voluntarios/selecao/alocacao/grupos?prog=BAJA&rodada=12: the WhatsApp group and the note of each activity, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import AllocationGroupsScreen from '#lib/screens/gestao/voluntarios/AllocationGroupsScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<AllocationGroupsScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
