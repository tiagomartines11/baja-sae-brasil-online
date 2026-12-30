<!--
	"Evento de teste", on every page of a test event, so that nobody takes what
	is there for real. Nothing at all in any other event.
-->
<script lang="ts">
	import StatusFlag from './StatusFlag.svelte';

	let { event }: { event: { test?: boolean } | null | undefined } = $props();
</script>

{#if event?.test}<StatusFlag kind="warn" text="Evento de teste" />{/if}
