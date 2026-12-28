<!-- What a screen for logged-in people shows to the others. -->
<script lang="ts">
	import type { Snippet } from 'svelte';
	import { page } from '$app/state';
	import Notice from '#lib/components/Notice.svelte';
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	let { title, children }: { /** What the page is, for whoever cannot see it. */ title: string; children: Snippet } = $props();
</script>

{#if session.status === 'loggedIn'}
	{@render children()}
{:else}
	<h1>{title}</h1>
	{#if session.status === 'loading'}
		<div role="status" aria-label="Carregando">
			<span class="placeholder" style="height: 220px"></span>
		</div>
	{:else if session.status === 'loggedOut'}
		<Notice title="Entre para continuar">Use o mesmo usuário e senha do fórum.</Notice>
		<a class="button primary" href={loginAddress(page.url.pathname + page.url.search)}>Entrar</a>
	{:else}
		<Notice kind="danger" title="Sem conexão com o servidor">Verifique sua internet e tente de novo.</Notice>
		<button type="button" class="button" onclick={() => session.ask()}>Tentar de novo</button>
	{/if}
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	.button {
		margin-top: var(--space-4);
	}
</style>
