<!-- What a screen of the registry shows when its data did not come. -->
<script lang="ts">
	import type { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { OTHER_PERSON } from '#lib/session/session.svelte.ts';

	let { title, error, onretry }: { title: string; error: ApiError; onretry: () => void } = $props();
</script>

<h1>{title}</h1>
{#if error.httpStatus === 403 && error.code !== OTHER_PERSON}
	<Notice kind="warn" title="Você não cuida das equipes deste programa">Se deveria, fale com quem organiza o programa.</Notice>
{:else if error.httpStatus === 404}
	<Notice kind="warn" title="Não encontrado">{error.message}</Notice>
{:else}
	<Notice kind="danger" title="Não foi possível abrir a página">{error.message}</Notice>
	<button type="button" class="button" onclick={onretry}>Tentar de novo</button>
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
