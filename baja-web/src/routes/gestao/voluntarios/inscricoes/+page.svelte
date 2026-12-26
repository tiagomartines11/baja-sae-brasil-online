<!-- /gestao/voluntarios/inscricoes?prog=BAJA&evento=3: who signed up for an event, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import SignupsScreen from '#lib/screens/gestao/voluntarios/SignupsScreen.svelte';
	import WithEvent from '#lib/screens/gestao/voluntarios/WithEvent.svelte';
	import type { ManagedEvent, ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Inscrições de voluntários">
	{#snippet children(program: ManagedProgram)}
		<WithEvent title="Inscrições de voluntários" {program}>
			{#snippet children(event: ManagedEvent)}<SignupsScreen {program} {event} />{/snippet}
		</WithEvent>
	{/snippet}
</ManagedPage>
