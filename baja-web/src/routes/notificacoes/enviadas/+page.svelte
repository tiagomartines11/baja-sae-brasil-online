<!-- Notificações enviadas: /notificacoes/enviadas?evt=26BR -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import NeedsLogin from '#lib/screens/fila/components/NeedsLogin.svelte';
	import { eventIn } from '#lib/screens/fila/place.ts';
	import SentPage from '#lib/screens/notificacoes/SentPage.svelte';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
	const evt = $derived(parameters && eventIn(parameters));
</script>

<svelte:head><title>Notificações enviadas - {site.name}</title></svelte:head>

<div class="page">
	<NeedsLogin title="Notificações enviadas">
		{#if evt !== null}
			{#key evt}<SentPage {evt} />{/key}
		{:else}
			<Notice kind="warn" title="Falta dizer qual é o evento">O endereço está incompleto. <a href="/">Ver os meus eventos</a></Notice>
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
