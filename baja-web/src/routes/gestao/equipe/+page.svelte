<!-- One permanent team: /gestao/equipe?prog=BAJA&id=12, or id=nova for one more -->
<script lang="ts">
	import { site } from '#site';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import NewTeamPage from '#lib/screens/equipes/NewTeamPage.svelte';
	import { programIn, recordIn } from '#lib/screens/equipes/place.ts';
	import TeamPage from '#lib/screens/equipes/TeamPage.svelte';
	import NeedsLogin from '#lib/screens/fila/components/NeedsLogin.svelte';
	import { FRONT_PAGE_PATH } from '#lib/site/navigation.ts';

	// What comes after "?" does not exist while the pages are being built.
	const parameters = $derived(browser ? page.url.searchParams : null);
	const program = $derived(parameters && programIn(parameters));
	const id = $derived(parameters && recordIn(parameters, 'id'));
</script>

<svelte:head><title>Equipe permanente - {site.name}</title></svelte:head>

<div class="page">
	<NeedsLogin title="Equipe permanente">
		{#if program === null || id === null}
			<Notice kind="warn" title="Falta dizer qual é a equipe">O endereço está incompleto. <a href={FRONT_PAGE_PATH}>Ir para o Início</a></Notice>
		{:else if id === 'new'}
			<NewTeamPage {program} />
		{:else}
			{#key `${program}/${id}`}<TeamPage {program} {id} />{/key}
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
