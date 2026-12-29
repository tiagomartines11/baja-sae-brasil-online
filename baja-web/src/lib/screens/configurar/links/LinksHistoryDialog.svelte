<!-- Who changed the links, when, and what each one changed. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { when } from '../texts.ts';
	import LinkChanges from './LinkChanges.svelte';
	import { linksLinePath, type EventLinksLine, type LinksHistoryLine, type StoredLink } from './linksApi.ts';

	let {
		isOpen,
		event,
		history,
		onuse,
		onclose
	}: {
		isOpen: boolean;
		event: string;
		history: LinksHistoryLine[];
		/** Puts an older list on the screen. */
		onuse: (links: StoredLink[]) => void;
		onclose: () => void;
	} = $props();

	let open = $state<number | null>(null);
	let line = $state.raw<EventLinksLine | null>(null);
	let error = $state('');

	async function show(one: LinksHistoryLine) {
		if (open === one.id) {
			open = null;
			return;
		}
		open = one.id;
		line = null;
		error = '';
		try {
			const answer = await session.get<EventLinksLine>(linksLinePath(event, one.id));
			if (open === one.id) line = answer;
		} catch (cause) {
			if (open === one.id) error = cause instanceof ApiError ? cause.message : 'Não foi possível abrir esta linha.';
		}
	}
	const whatWasDone = ({ action, origin }: LinksHistoryLine) =>
		({ salvar: 'Salvou', conferir: 'Conferiu os links copiados, sem mudar nada', copiar: `Copiou do evento ${origin}`, importar: 'Trouxe do menu do evento' })[action];
</script>

<Dialog {isOpen} wide title="Histórico" {onclose}>
	{#if history.length === 0}<p>Ninguém salvou links neste evento ainda.</p>{/if}
	<ol>
		{#each history as one (one.id)}
			<li>
				<p><strong>{one.username}</strong> · {when(one.at)}</p>
				<p>{whatWasDone(one)}</p>
				<button type="button" class="button" aria-expanded={open === one.id} onclick={() => show(one)}>O que mudou</button>
				{#if open === one.id}
					<div class="detail">
						{#if line !== null}
							{@const after = line.after.links}
							<LinkChanges before={line.before?.links ?? []} {after} />
							<button type="button" class="button" onclick={() => onuse(after)}>Pôr na tela esta versão</button>
						{:else}
							<p role="status">{error || 'Carregando…'}</p>
						{/if}
					</div>
				{/if}
			</li>
		{/each}
	</ol>
	<p class="close"><button type="button" class="button" onclick={onclose}>Fechar</button></p>
</Dialog>

<style>
	ol {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	.button {
		margin-top: var(--space-2);
	}
	.detail {
		min-height: 120px;
		margin-top: var(--space-3);
	}
	.close {
		margin-top: var(--space-3);
	}
</style>
