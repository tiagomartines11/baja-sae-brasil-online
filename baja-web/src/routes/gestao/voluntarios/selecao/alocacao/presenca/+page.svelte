<!-- /gestao/voluntarios/selecao/alocacao/presenca?prog=BAJA&rodada=12: who came, day by day. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import AttendanceScreen from '#lib/screens/gestao/voluntarios/AttendanceScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<AttendanceScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
