<!-- /gestao/voluntarios/cadastro?prog=BAJA&id=12: one registration and its person, for HR. -->
<script lang="ts">
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import RecordScreen from '#lib/screens/gestao/voluntarios/RecordScreen.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';

	const id = $derived(browser ? (page.url.searchParams.get('id') ?? '') : '');
</script>

<ManagedPage title="Cadastro de voluntário" needsRegistrations>
	{#snippet children(program: ManagedProgram)}
		{#key id}<RecordScreen {program} {id} />{/key}
	{/snippet}
</ManagedPage>
