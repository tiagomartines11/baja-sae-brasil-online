<!--
	The list behind the status bar: every save of this person that has not
	reached the server.

	While it is open its rows stay where they are, also when saves leave: a row
	that moved up would put "Descartar" of another car under the finger. Only
	the title of each row follows what happens.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import Dialog from './Dialog.svelte';
	import { isBehindAnother, isStuck, type Save } from './outbox.ts';
	import { outbox } from './outbox.svelte.ts';
	import { ACTION_NAMES, hourOnDevice, problemText, problemTitle } from './texts.ts';

	let { user, isOpen, onclose }: { user: string | null; isOpen: boolean; onclose: () => void } = $props();

	/** First what needs the person, then what does not get through. */
	const urgency = (save: Save) => (save.status === 'attention' ? 0 : isStuck(save) ? 1 : 2);
	const now = $derived(outbox.savesOf(user));
	/** Goes up when the person asks for the list as it is now. */
	let round = $state(0);
	/** As they were when the list opened. */
	const saves = $derived.by(() => {
		void [isOpen, round];
		return untrack(() => now.toSorted((one, other) => urgency(one) - urgency(other) || one.order - other.order));
	});
	const nowOf = (save: Save) => now.find((one) => one.id === save.id);
	const isOld = $derived(
		now.length !== saves.length ||
			saves.some((save) => {
				const live = nowOf(save);
				return live === undefined || urgency(live) !== urgency(save);
			})
	);
	function titleOf(save: Save): string {
		const live = nowOf(save);
		if (live === undefined) return 'não está mais esperando';
		if (live.status === 'attention') return problemTitle(live.problem!);
		if (isStuck(live)) return 'envio parado';
		return isBehindAnother(now, live) ? 'espera a anterior' : 'aguardando envio';
	}
	/** The save whose "Descartar" was pressed once. */
	let discarding = $state<string | null>(null);

	function addressOf(save: Save): string {
		const isWholeScore = save.action === 'save' || save.action === 'clear';
		return `/notas?evt=${encodeURIComponent(save.evt)}&p=${encodeURIComponent(save.p)}${isWholeScore ? `&carro=${save.car}` : ''}&resolver=${save.id}`;
	}

	async function decide(done: Promise<void>) {
		await done;
		discarding = null;
		round++;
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
					<strong title={titleOf(save)}>Carro {save.car}: {titleOf(save)}</strong>
					<span class="about">{ACTION_NAMES[save.action]} em {save.provaName}, {hourOnDevice(save.createdAt)}</span>
					{#if save.summary.length > 0}
						<span class="values">{save.summary.map(({ name, value }) => `${name}: ${value}`).join(' · ')}</span>
					{/if}
					{#if isStuck(save)}
						<p>O servidor respondeu {save.failures} vezes que não conseguiu salvar. O que você digitou está neste aparelho, e o app continua tentando. Se demorar, avise a organização.</p>
					{/if}
					{#if save.status === 'attention'}
						<p>{problemText(save.problem!)}</p>
						<div class="choices">
							{#if save.problem?.reason === 'refused'}
								<button type="button" class="button" disabled={!nowOf(save)} onclick={() => decide(outbox.tryAgain(save.id))}>Tentar de novo</button>
							{/if}
							<a class="button" href={addressOf(save)} onclick={close}>Abrir</a>
							{#if discarding === save.id}
								<button type="button" class="button danger" disabled={!nowOf(save)} onclick={() => decide(outbox.discard(save.id))}>Descartar mesmo</button>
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
		{#if saves.length > 0}
			<button type="button" class="button" disabled={!isOld} onclick={() => round++}>Atualizar a lista</button>
			<button type="button" class="button" disabled={!now.some((save) => save.status === 'waiting')} onclick={() => outbox.send()}>Enviar agora</button>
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
		/* One line, always: it changes while the list is open. */
		overflow: hidden;
		font: 600 17px/22px var(--font-data);
		text-overflow: ellipsis;
		white-space: nowrap;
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
