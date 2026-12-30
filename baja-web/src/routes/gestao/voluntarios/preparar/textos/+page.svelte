<!-- /gestao/voluntarios/preparar/textos?prog=BAJA&evento=3: the e-mails, and what people accept. -->
<script lang="ts">
	import EventTextsScreen from '#lib/screens/gestao/voluntarios/EventTextsScreen.svelte';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import type { SetupEvent } from '#lib/screens/gestao/voluntarios/setup.ts';
	import WithSetupEvent from '#lib/screens/gestao/voluntarios/WithSetupEvent.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Textos e e-mails" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithSetupEvent title="Textos e e-mails" {program}>
			{#snippet children(event: SetupEvent)}<EventTextsScreen {program} {event} />{/snippet}
		</WithSetupEvent>
	{/snippet}
</ManagedPage>
