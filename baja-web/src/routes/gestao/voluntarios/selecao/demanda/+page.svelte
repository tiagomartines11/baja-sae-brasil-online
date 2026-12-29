<!-- /gestao/voluntarios/selecao/demanda?prog=BAJA&rodada=12: how many people each day, and for what. -->
<script lang="ts">
	import DemandScreen from '#lib/screens/gestao/voluntarios/DemandScreen.svelte';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import { roundAddress, type RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Demanda">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Demanda" {program}>
			{#snippet children(round: RoundHead)}
				<DemandScreen program={program.id} round={round.id} mayPrepare={program.may_prepare}>
					{#snippet links()}
						{@const hasWholeEvent = round.linked_event !== null && round.kind === 'presenca'}
						{#if program.may_prepare || hasWholeEvent}
							<p class="links">
								{#if program.may_prepare}<a href={roundAddress(program.id, round.id, 'lideres')}>Quem lidera cada atividade</a>{/if}
								{#if hasWholeEvent}<a href={roundAddress(program.id, round.id, 'demanda/evento')}>O evento inteiro, por cargo</a>{/if}
							</p>
						{/if}
					{/snippet}
				</DemandScreen>
			{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>

<style>
	.links {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-6);
	}
	a {
		display: inline-block;
		padding: 10px 0;
		color: var(--link);
	}
</style>
