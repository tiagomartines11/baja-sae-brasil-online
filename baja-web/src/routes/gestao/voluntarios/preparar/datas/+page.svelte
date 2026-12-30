<!-- /gestao/voluntarios/preparar/datas?prog=BAJA&evento=3: names, dates and deadlines. -->
<script lang="ts">
	import EventDatesScreen from '#lib/screens/gestao/voluntarios/EventDatesScreen.svelte';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import type { SetupEvent } from '#lib/screens/gestao/voluntarios/setup.ts';
	import WithSetupEvent from '#lib/screens/gestao/voluntarios/WithSetupEvent.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Datas e nomes" isToPrepare>
	{#snippet children(program: ManagedProgram)}
		<WithSetupEvent title="Datas e nomes" {program}>
			{#snippet children(event: SetupEvent)}<EventDatesScreen {program} {event} />{/snippet}
		</WithSetupEvent>
	{/snippet}
</ManagedPage>
