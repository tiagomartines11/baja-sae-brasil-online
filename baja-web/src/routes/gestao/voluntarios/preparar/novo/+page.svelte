<!-- /gestao/voluntarios/preparar/novo?prog=BAJA&evento=3: a new event from that one. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import NewEventScreen from '#lib/screens/gestao/voluntarios/NewEventScreen.svelte';
	import type { SetupEvent } from '#lib/screens/gestao/voluntarios/setup.ts';
	import WithSetupEvent from '#lib/screens/gestao/voluntarios/WithSetupEvent.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Novo evento" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithSetupEvent title="Novo evento" {program} label="Copiar de">
			{#snippet children(event: SetupEvent)}<NewEventScreen {program} {event} />{/snippet}
		</WithSetupEvent>
	{/snippet}
</ManagedPage>
