<!--
	/gestao/voluntarios?prog=BAJA: the registrations, for HR. It opens with the
	ones waiting. Who signed up for an event is another page.
-->
<script lang="ts">
	import RegistrationsScreen from '#lib/screens/gestao/voluntarios/RegistrationsScreen.svelte';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Cadastros de voluntários" needsRegistrations>
	{#snippet children(program: ManagedProgram)}<RegistrationsScreen {program} />{/snippet}
</ManagedPage>
