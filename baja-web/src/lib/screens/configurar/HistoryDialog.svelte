<!-- Who changed the config, when and why, and what each one changed. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { configPath, type ConfigLine, type ConfigPage, type Content, type HistoryLine } from './configApi.ts';
	import ContentDiff from './ContentDiff.svelte';
	import { historyText, when } from './texts.ts';

	let {
		isOpen,
		config,
		isLocked = false,
		onuse,
		onclose
	}: {
		isOpen: boolean;
		config: ConfigPage;
		/** The event has ended: a version is only shown. */
		isLocked?: boolean;
		/** Puts a version in the editor. */
		onuse: (content: Content, origin: string) => void;
		onclose: () => void;
	} = $props();

	let open = $state<number | null>(null);
	let line = $state.raw<ConfigLine | null>(null);
	let error = $state('');

	async function show(one: HistoryLine) {
		if (open === one.id) {
			open = null;
			return;
		}
		open = one.id;
		line = null;
		error = '';
		try {
			const answer = await session.get<ConfigLine>(configPath(config.event.id, config.kind, config.id, one.id));
			if (open === one.id) line = answer;
		} catch (cause) {
			if (open === one.id) error = cause instanceof ApiError ? cause.message : 'Não foi possível abrir esta linha.';
		}
	}
	const OUTSIDE = 'Mudou fora deste editor: em uma página antiga, pela contagem de voltas ou pelas chaves. Não se sabe por quem.';
</script>

<Dialog {isOpen} wide title="Histórico" {onclose}>
	{#if config.changed_elsewhere}<p class="outside">{OUTSIDE}</p>{/if}
	{#if config.history.length === 0}<p>Nada foi salvo neste editor ainda. O que mudou nas páginas antigas não aparece aqui.</p>{/if}
	<ol>
		{#each config.history as one (one.id)}
			<li>
				<p><strong>{one.username}</strong> · {when(one.at)}</p>
				<p>{historyText(one)}{one.reason === null ? '' : `. Motivo: ${one.reason}`}</p>
				<button type="button" class="button" aria-expanded={open === one.id} onclick={() => show(one)}>O que mudou</button>
				{#if open === one.id}
					<div class="detail">
						{#if line !== null}
							{@const { before, after } = line}
							{#if before === null}<p>Foi a primeira versão.</p>{:else}<ContentDiff {before} {after} nothing="Só mudou a ordem dos itens." />{/if}
							<div class="buttons">
								<button type="button" class="button" onclick={() => onuse(after, `histórico, ${when(one.at)}`)}>{isLocked ? 'Ver o texto desta versão' : 'Pôr no editor esta versão'}</button>
								{#if before !== null}<button type="button" class="button" onclick={() => onuse(before, `histórico, antes de ${when(one.at)}`)}>{isLocked ? 'Ver o texto de antes' : 'Pôr no editor a de antes'}</button>{/if}
							</div>
						{:else}
							<p role="status">{error || 'Carregando…'}</p>
						{/if}
					</div>
				{/if}
			</li>
			{#if one.changed_elsewhere}<li class="outside">{OUTSIDE}</li>{/if}
		{/each}
	</ol>
	<div class="buttons"><button type="button" class="button" onclick={onclose}>Fechar</button></div>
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
	li .button {
		margin-top: var(--space-2);
	}
	.outside {
		padding: var(--space-2) var(--space-3);
		border: 0;
		border-radius: var(--radius-control);
		background: var(--warn-soft);
	}
	.detail {
		min-height: 120px;
		margin-top: var(--space-3);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-3);
	}
</style>
