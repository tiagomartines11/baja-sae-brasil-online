<!-- /gestao/voluntarios/selecao/espera?prog=BAJA&rodada=12: calling somebody for an open place, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import WaitlistScreen from '#lib/screens/gestao/voluntarios/WaitlistScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Lista de espera">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Lista de espera" {program}>
			{#snippet children(round: RoundHead)}<WaitlistScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
