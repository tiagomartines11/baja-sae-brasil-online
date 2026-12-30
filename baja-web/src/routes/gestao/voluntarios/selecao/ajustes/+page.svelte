<!-- /gestao/voluntarios/selecao/ajustes?prog=BAJA&rodada=12: the hours of a normal day, the limit of people, the approvals. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import RoundSettingsScreen from '#lib/screens/gestao/voluntarios/RoundSettingsScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Ajustes da rodada" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Ajustes da rodada" {program}>
			{#snippet children(round: RoundHead)}<RoundSettingsScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
