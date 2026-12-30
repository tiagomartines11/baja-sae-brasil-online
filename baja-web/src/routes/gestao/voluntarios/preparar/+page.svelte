<!-- /gestao/voluntarios/preparar?prog=BAJA&evento=3: setting up an event, without a file. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import SetupScreen from '#lib/screens/gestao/voluntarios/SetupScreen.svelte';
	import type { SetupEvent } from '#lib/screens/gestao/voluntarios/setup.ts';
	import WithSetupEvent from '#lib/screens/gestao/voluntarios/WithSetupEvent.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Preparar" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithSetupEvent title="Preparar" {program} isStep={false}>
			{#snippet children(event: SetupEvent)}<SetupScreen {program} {event} />{/snippet}
		</WithSetupEvent>
	{/snippet}
</ManagedPage>
