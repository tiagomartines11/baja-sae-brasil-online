<!-- /gestao/voluntarios/selecao/demanda/evento?prog=BAJA&rodada=12: what the whole event of that round needs, with its other rounds. -->
<script lang="ts">
	import EventDemandScreen from '#lib/screens/gestao/voluntarios/EventDemandScreen.svelte';
	import LinkEventButton from '#lib/screens/gestao/voluntarios/components/LinkEventButton.svelte';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import WithRound from '#lib/screens/gestao/voluntarios/WithRound.svelte';
	import { roundAddress, type RoundHead } from '#lib/screens/gestao/voluntarios/rounds.ts';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';

	/** Just now, on this page. */
	let isLinked = $state(false);
</script>

<ManagedPage title="Demanda do evento inteiro">
	{#snippet children(program: ManagedProgram)}
		<WithRound title="Demanda do evento inteiro" {program} hasChoice={false}>
			{#snippet children(round: RoundHead)}
				<p><a href={roundAddress(program.id, round.id, 'demanda')}>Voltar para a demanda de {round.name}</a></p>
				{#if round.linked_event === null && !isLinked}
					<p>Esta rodada ainda não está ligada a um evento do site.</p>
					{#if program.may_prepare}<LinkEventButton program={program.id} round={round.id} onlinked={() => void (isLinked = true)} />{/if}
				{:else}
					<EventDemandScreen program={program.id} round={round.id} />
				{/if}
			{/snippet}
		</WithRound>
	{/snippet}
</ManagedPage>

<style>
	a {
		display: inline-block;
		padding: 10px 0;
		color: var(--link);
	}
</style>
