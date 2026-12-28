<!-- Filas: /filas, or /filas?evt=26BR for the queues of one event. -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import QueueLists from '#lib/screens/fila/components/QueueLists.svelte';
	import { eventIn } from '#lib/screens/fila/place.ts';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
</script>

<svelte:head><title>Filas - {site.name}</title></svelte:head>

<div class="page">
	{#if parameters !== null}
		{#key eventIn(parameters)}<QueueLists evt={eventIn(parameters)} />{/key}
	{:else}
		<h1>Filas</h1>
	{/if}
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	.page :global(.notice a) {
		color: var(--link);
	}
</style>
