<!--
	The frame of HR's pages: finds out which programs this person manages, and
	gives the page the one in the address (?prog=BAJA). Without it, the first.
-->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { title, children }: { title: string; children: Snippet<[ManagedProgram]> } = $props();

	type Answer = { programs: ManagedProgram[] };
	const screen = loadScreen<Answer>(() => `${API}/programs`);
	const asked = $derived(browser ? page.url.searchParams.get('prog') : null);
</script>

<svelte:head><title>{title} - Baja SAE BRASIL</title></svelte:head>

<div class="page">
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children({ programs }: Answer)}
			{@const program = asked === null ? programs[0] : programs.find(({ id }) => id === asked)}
			{#if programs.length > 1}
				<label class="programs">
					<span>Programa</span>
					<select class="input" value={program?.id} onchange={(event) => goto(`${MANAGE_VOLUNTEERS_PATH}?prog=${event.currentTarget.value}`)}>
						{#each programs as { id, name } (id)}<option value={id}>{name}</option>{/each}
					</select>
				</label>
			{/if}
			{#if program === undefined}
				<Notice kind="warn" title="Você não tem acesso a esta página">Se deveria ter, fale com quem administra os papéis.</Notice>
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
	.programs {
		display: grid;
		max-width: 320px;
		margin-bottom: var(--space-4);
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
