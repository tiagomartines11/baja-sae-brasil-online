<!-- /gestao/voluntarios/selecao/alocacao/papeis?prog=BAJA&rodada=12: who needs a role of the judge area because of where they work, for HR and whoever gives the roles. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import JudgeRolesScreen from '#lib/screens/gestao/voluntarios/JudgeRolesScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Alocação" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Alocação" {program}>
			{#snippet children(round: RoundHead)}<JudgeRolesScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
