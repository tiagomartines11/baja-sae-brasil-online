<!-- The registry of permanent teams: /gestao/equipes?prog=BAJA (lib/screens/equipes/place.ts has the rest of the address) -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import { programIn, recordIn, viewIn } from '#lib/screens/equipes/place.ts';
	import RegistryPage from '#lib/screens/equipes/RegistryPage.svelte';
	import NeedsLogin from '#lib/screens/fila/components/NeedsLogin.svelte';
	import { FRONT_PAGE_PATH } from '#lib/site/navigation.ts';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
	const program = $derived(parameters && programIn(parameters));
</script>

<svelte:head><title>Equipes permanentes - {site.name}</title></svelte:head>

<div class="page">
	<NeedsLogin title="Equipes permanentes">
		{#if parameters !== null && program !== null}
			{#key program}<RegistryPage {program} view={viewIn(parameters)} schoolId={recordIn(parameters, 'escola')} />{/key}
		{:else}
			<Notice kind="warn" title="Falta dizer qual é o programa">O endereço está incompleto. <a href={FRONT_PAGE_PATH}>Ir para o Início</a></Notice>
		{/if}
	</NeedsLogin>
</div>

<style>
	.page {
		max-width: var(--size-content);
		margin: 0 auto;
	}
	.page :global(.notice a) {
		color: var(--link);
	}
</style>
