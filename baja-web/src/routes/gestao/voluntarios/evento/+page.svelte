<!-- /gestao/voluntarios/evento?prog=BAJA&evento=3: how the sign-up of an event is going, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import EventScreen from '#lib/screens/gestao/voluntarios/EventScreen.svelte';
	import WithEvent from '#lib/screens/gestao/voluntarios/WithEvent.svelte';
	import type { ManagedEvent, ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Prazos e convites">
	{#snippet children(program: ManagedProgram)}
		<WithEvent title="Prazos e convites" {program}>
			{#snippet children(event: ManagedEvent)}<EventScreen {program} {event} />{/snippet}
		</WithEvent>
	{/snippet}
</ManagedPage>
