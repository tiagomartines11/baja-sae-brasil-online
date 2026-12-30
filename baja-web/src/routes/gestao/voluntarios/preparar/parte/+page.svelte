<!-- /gestao/voluntarios/preparar/parte?prog=BAJA&evento=3&rodada=12: one part of the event. -->
<script lang="ts">
	import SetupRoundScreen from '#lib/screens/gestao/voluntarios/SetupRoundScreen.svelte';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import type { SetupEvent } from '#lib/screens/gestao/voluntarios/setup.ts';
	import WithSetupEvent from '#lib/screens/gestao/voluntarios/WithSetupEvent.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Atividades e itens" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithSetupEvent title="Atividades e itens" {program}>
			{#snippet children(event: SetupEvent)}<SetupRoundScreen {program} {event} />{/snippet}
		</WithSetupEvent>
	{/snippet}
</ManagedPage>
