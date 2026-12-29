<!-- What a screen of the registry shows when its data did not come. -->
<script lang="ts">
	import type { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { OTHER_PERSON } from '#lib/session/session.svelte.ts';

	let {
		title,
		error,
		refused = 'Você não cuida das equipes deste programa',
		help = 'Se deveria, fale com quem organiza o programa.',
		onretry
	}: {
		title: string;
		error: ApiError;
		/** Said to who may not open it. */
		refused?: string;
		help?: string;
		onretry: () => void;
	} = $props();
</script>

<h1>{title}</h1>
{#if error.httpStatus === 403 && error.code !== OTHER_PERSON}
	<Notice kind="warn" title={refused}>{help}</Notice>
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
