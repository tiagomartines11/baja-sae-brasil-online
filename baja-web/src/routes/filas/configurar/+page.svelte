<!-- The settings of an event's queues: /filas/configurar?evt=26BR -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import NeedsLogin from '#lib/screens/fila/components/NeedsLogin.svelte';
	import QueueSettings from '#lib/screens/fila/components/QueueSettings.svelte';
	import { eventIn, QUEUES_PATH } from '#lib/screens/fila/place.ts';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
	const evt = $derived(parameters && eventIn(parameters));
</script>

<svelte:head><title>Configurar filas - {site.name}</title></svelte:head>

<div class="page">
	<NeedsLogin title="Configurar filas">
		{#if evt !== null}
			{#key evt}<QueueSettings {evt} />{/key}
		{:else}
			<Notice kind="warn" title="Falta dizer qual é o evento">O endereço está incompleto. <a href={QUEUES_PATH}>Ver as minhas filas</a></Notice>
		{/if}
	</NeedsLogin>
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
