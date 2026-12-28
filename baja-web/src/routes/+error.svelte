<!--
	What the visitor sees when the address leads nowhere, or a page fails to
	open. nginx answers unknown addresses with this page (404.html in the build).
-->
<script lang="ts">
	import { site } from '#site';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import { RESULTS_PATH } from '#lib/site/navigation.ts';

	const isMissing = $derived(page.status === 404);
</script>

<svelte:head><title>{isMissing ? 'Página não encontrada' : 'Erro'} - {site.name}</title></svelte:head>

<h1 class="visually-hidden">{isMissing ? 'Página não encontrada' : 'Erro'}</h1>
<Notice kind="danger" title={isMissing ? 'Esta página não existe' : 'Não foi possível abrir esta página'}>
	{isMissing ? 'Confira o endereço.' : 'Verifique sua conexão e tente de novo.'}
	<a href={RESULTS_PATH}>Ver os resultados</a>
</Notice>

<style>
	a {
		color: var(--link);
	}
</style>
