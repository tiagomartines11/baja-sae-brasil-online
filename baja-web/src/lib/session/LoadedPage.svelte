<!--
	What a page shows until its data is there: grey blocks, "Entre para
	continuar", or what went wrong. Then `children`, with the data.
-->
<script lang="ts" generics="Answer">
	import type { Snippet } from 'svelte';
	import { browser } from '$app/env';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import type { Screen } from './loadScreen.svelte.ts';
	import { loginAddress } from './loginTrip.ts';

	let {
		screen,
		visitorText,
		children
	}: {
		screen: Screen<Answer>;
		/** What logging in is good for here. */
		visitorText: string;
		children: Snippet<[Answer]>;
	} = $props();
</script>

{#if screen.view === 'loading'}
	<div class="loading" role="status" aria-label="Carregando">
		{#each [96, 56, 56, 56] as height, row (row)}<span class="placeholder" style="height: {height}px"></span>{/each}
	</div>
{:else if screen.view === 'visitor'}
	<p>{visitorText}</p>
	<p class="actions"><a class="button primary" href={loginAddress(browser ? page.url.pathname + page.url.search : '/')}>Entrar</a></p>
{:else if screen.view === 'failed'}
	<Notice kind="danger" title="Não foi possível abrir esta página">
		{screen.error?.message ?? 'Sem conexão com o servidor. Verifique sua internet e tente de novo.'}
	</Notice>
	<p class="actions"><button type="button" class="button" onclick={() => screen.reload()}>Tentar de novo</button></p>
{:else if screen.data !== null}
	{@render children(screen.data)}
{/if}

<style>
	.loading {
		display: grid;
		gap: var(--space-3);
	}
	.actions {
		margin-top: var(--space-6);
	}
</style>
