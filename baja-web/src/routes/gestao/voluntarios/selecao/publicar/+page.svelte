<!-- /gestao/voluntarios/selecao/publicar?prog=BAJA&rodada=12: the result goes out. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import PublicationScreen from '#lib/screens/gestao/voluntarios/PublicationScreen.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import type { RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Publicação">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Publicação" {program}>
			{#snippet children(round: RoundHead)}<PublicationScreen {program} {round} />{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>
