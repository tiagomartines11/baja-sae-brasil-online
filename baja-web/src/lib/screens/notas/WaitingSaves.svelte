<!-- The list behind the status bar: every save of this person that has not reached the server. -->
<script lang="ts">
	import Dialog from './Dialog.svelte';
	import type { Save } from './outbox.ts';
	import { outbox } from './outbox.svelte.ts';
	import { ACTION_NAMES, hourOnDevice, problemText, problemTitle } from './texts.ts';

	let { user, isOpen, onclose }: { user: string | null; isOpen: boolean; onclose: () => void } = $props();

	const saves = $derived(outbox.savesOf(user).toSorted((one, other) => (one.status === other.status ? one.order - other.order : one.status === 'attention' ? -1 : 1)));
	/** The save whose "Descartar" was pressed once. */
	let discarding = $state<string | null>(null);

	function addressOf(save: Save): string {
		const isWholeScore = save.action === 'save' || save.action === 'clear';
		return `/notas?evt=${encodeURIComponent(save.evt)}&p=${encodeURIComponent(save.p)}${isWholeScore ? `&carro=${save.car}` : ''}&resolver=${save.id}`;
	}

	function close() {
		discarding = null;
		onclose();
	}
</script>

<Dialog {isOpen} title="Notas neste aparelho" onclose={close}>
	{#if saves.length === 0}
		<p>Tudo o que você salvou neste aparelho já está no servidor.</p>
	{:else}
		<p>Estas notas ainda não estão no servidor. As que não precisam de você são enviadas sozinhas quando houver conexão.</p>
		<ul>
			{#each saves as save (save.id)}
				<li class={save.status}>
					<strong>Carro {save.car}: {save.status === 'attention' ? problemTitle(save.problem!) : 'aguardando envio'}</strong>
					<span class="about">{ACTION_NAMES[save.action]} em {save.provaName}, {hourOnDevice(save.createdAt)}</span>
					{#if save.summary.length > 0}
						<span class="values">{save.summary.map(({ name, value }) => `${name}: ${value}`).join(' · ')}</span>
					{/if}
					{#if save.status === 'attention'}
						<p>{problemText(save.problem!)}</p>
						<div class="choices">
							{#if save.problem?.reason === 'refused'}
								<button type="button" class="button" onclick={() => outbox.tryAgain(save.id)}>Tentar de novo</button>
							{/if}
							<a class="button" href={addressOf(save)} onclick={close}>Abrir</a>
							{#if discarding === save.id}
								<button type="button" class="button danger" onclick={() => outbox.discard(save.id)}>Descartar mesmo</button>
							{:else}
								<button type="button" class="button quiet" onclick={() => (discarding = save.id)}>Descartar</button>
							{/if}
						</div>
					{/if}
				</li>
			{/each}
		</ul>
	{/if}
	<div class="actions">
		{#if saves.some((save) => save.status === 'waiting')}
			<button type="button" class="button" onclick={() => outbox.send()}>Enviar agora</button>
		{/if}
		<button type="button" class="button primary" onclick={close}>Fechar</button>
	</div>
</Dialog>

<style>
	ul {
		display: grid;
		gap: var(--space-3);
		margin: var(--space-4) 0 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		gap: var(--space-1);
		padding: var(--space-3);
		border: 1px solid var(--line);
		border-left: 4px solid var(--warn);
		border-radius: var(--radius-control);
		overflow-wrap: anywhere;
	}
	li.attention {
		border-left-color: var(--danger);
	}
	strong {
		font: 600 17px/22px var(--font-data);
	}
	.about {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 20px;
	}
	.values {
		font: 600 16px/22px var(--font-data);
	}
	.choices {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-1);
	}
	.danger {
		border-color: var(--danger);
		color: var(--danger);
	}
</style>
