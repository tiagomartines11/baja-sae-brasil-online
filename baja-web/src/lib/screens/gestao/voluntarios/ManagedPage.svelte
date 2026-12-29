<!--
	The frame of HR's pages: finds out which programs this person manages, and
	gives the page the one in the address (?prog=BAJA). Without it, the first.
	Above the page, the way to the others.
-->
<script lang="ts">
	import { site } from '#site';
	import type { Snippet } from 'svelte';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';
	import { API, type ManagedProgram } from './words.ts';

	let {
		title,
		needsRegistrations = false,
		children
	}: {
		title: string;
		/** A regional has events of its own, and its registrations are of the program above. */
		needsRegistrations?: boolean;
		children: Snippet<[ManagedProgram]>;
	} = $props();

	const SECTIONS = [
		{ name: 'Cadastros', path: MANAGE_VOLUNTEERS_PATH, ofRegistrations: true },
		{ name: 'Inscrições', path: `${MANAGE_VOLUNTEERS_PATH}/inscricoes`, ofRegistrations: false },
		{ name: 'Prazos e convites', path: `${MANAGE_VOLUNTEERS_PATH}/evento`, ofRegistrations: false },
		{ name: 'Preparar', path: `${MANAGE_VOLUNTEERS_PATH}/preparar`, ofRegistrations: false },
		{ name: 'Seleção', path: `${MANAGE_VOLUNTEERS_PATH}/selecao`, ofRegistrations: false },
		{ name: 'Repetidos', path: `${MANAGE_VOLUNTEERS_PATH}/repetidos`, ofRegistrations: true }
	];
	const path = $derived(page.url.pathname.replace(/\/$/, ''));
	const isHere = (section: string) => path === section || (section === MANAGE_VOLUNTEERS_PATH ? path === `${section}/cadastro` : path.startsWith(`${section}/`));

	type Answer = { programs: ManagedProgram[] };
	const screen = loadScreen<Answer>(() => `${API}/programs`);
	const asked = $derived(browser ? page.url.searchParams.get('prog') : null);
</script>

<svelte:head><title>{title} - {site.name}</title></svelte:head>

<div class="page">
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children({ programs }: Answer)}
			{@const program = asked === null ? programs[0] : programs.find(({ id }) => id === asked)}
			{#if program !== undefined}
				<nav aria-label="Gestão de voluntários">
					{#each SECTIONS.filter(({ ofRegistrations }) => program.keeps_registrations || !ofRegistrations) as section (section.path)}
						<a href="{section.path}?prog={program.id}" aria-current={isHere(section.path) ? 'page' : undefined}>{section.name}</a>
					{/each}
				</nav>
			{/if}
			{#if programs.length > 1}
				<label class="programs">
					<span>Programa</span>
					<select class="input" value={program?.id} onchange={(event) => goto(`${SECTIONS.find(({ path: section }) => isHere(section))?.path ?? MANAGE_VOLUNTEERS_PATH}?prog=${event.currentTarget.value}`)}>
						{#each programs as { id, name } (id)}<option value={id}>{name}</option>{/each}
					</select>
				</label>
			{/if}
			{#if program === undefined}
				<Notice kind="warn" title="Você não tem acesso a esta página">Se deveria ter, fale com quem administra os papéis.</Notice>
			{:else if needsRegistrations && !program.keeps_registrations}
				<Notice kind="info" title="Os cadastros de {program.name} ficam no programa principal">Aqui você vê as inscrições e os prazos.</Notice>
			{:else}
				{#key program.id}{@render page_(program)}{/key}
			{/if}
		{/snippet}
	</LoadedPage>
</div>

{#snippet page_(program: ManagedProgram)}{@render children(program)}{/snippet}

<style>
	.page {
		max-width: var(--size-content);
		margin: 0 auto;
	}
	nav {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-4);
		margin-bottom: var(--space-6);
		border-bottom: 1px solid var(--line);
	}
	nav a {
		display: inline-flex;
		align-items: center;
		min-height: var(--size-touch);
		border-bottom: 3px solid transparent;
		color: var(--ink-muted);
		font: 600 16px/24px var(--font-data);
		text-decoration: none;
	}
	@media (min-width: 600px) {
		nav {
			gap: 0 var(--space-6);
		}
	}
	@media (max-width: 599px) {
		nav a {
			font-size: 15px;
		}
	}
	nav a:hover {
		color: var(--ink);
	}
	nav a[aria-current] {
		border-color: var(--action);
		color: var(--ink);
	}
	.programs {
		display: grid;
		max-width: 320px;
		margin-bottom: var(--space-4);
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
