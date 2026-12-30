<!--
	In a page of a regional, before confirming a decision: there is one
	registration for all of Baja, so the decision counts everywhere.
-->
<script lang="ts">
	import type { ManagedProgram } from '../words.ts';

	let { program }: { program: Pick<ManagedProgram, 'registrations_of'> } = $props();
</script>

{#if program.registrations_of !== null}<p><strong>Esta decisão vale para toda a {program.registrations_of.name}.</strong></p>{/if}
