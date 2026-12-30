<!-- /gestao/voluntarios/repetidos/par?prog=BAJA&par=7: two records side by side, for HR. -->
<script lang="ts">
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import PairScreen from '#lib/screens/gestao/voluntarios/PairScreen.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';

	const id = $derived(browser ? (page.url.searchParams.get('par') ?? '') : '');
</script>

<ManagedPage title="Dois cadastros" needsRegistrations isToPrepare>
	{#snippet children(program: ManagedProgram)}{#key id}<PairScreen {program} {id} />{/key}{/snippet}
</ManagedPage>
