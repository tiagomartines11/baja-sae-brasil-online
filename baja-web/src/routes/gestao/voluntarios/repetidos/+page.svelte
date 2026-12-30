<!-- /gestao/voluntarios/repetidos?prog=BAJA: records that may be the same person, for HR. -->
<script lang="ts">
	import ManagedPage from '#lib/screens/gestao/voluntarios/ManagedPage.svelte';
	import DuplicatesScreen from '#lib/screens/gestao/voluntarios/DuplicatesScreen.svelte';
	import type { ManagedProgram } from '#lib/screens/gestao/voluntarios/words.ts';
</script>

<ManagedPage title="Cadastros repetidos" needsRegistrations isToPrepare>
	{#snippet children(program: ManagedProgram)}<DuplicatesScreen {program} />{/snippet}
</ManagedPage>
