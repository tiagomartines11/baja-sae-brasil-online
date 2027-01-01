<!-- /gestao/voluntarios/selecao/alocacao/dia?prog=BAJA&rodada=12&dia=2027-03-20: who works where on one day, and moving them. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import DayScreen from '#lib/screens/gestao/voluntarios/DayScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<DayScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
