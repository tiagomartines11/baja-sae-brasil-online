<!-- The last five versions, kept by themselves, and those somebody gave a name. The old pages show the same ones. -->
<script lang="ts">
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import type { ConfigPage, Content } from './configApi.ts';
	import ContentDiff from './ContentDiff.svelte';
	import { backupName } from './texts.ts';

	let {
		isOpen,
		backups,
		typed,
		isLocked = false,
		busy,
		message,
		onuse,
		onkeep,
		onremove,
		onclose
	}: {
		isOpen: boolean;
		backups: ConfigPage['backups'];
		typed: Content;
		/** The event has ended: they can be read, and not kept or deleted. */
		isLocked?: boolean;
		busy: boolean;
		/** What became of keeping or deleting one. */
		message: string;
		onuse: (text: string, name: string) => void;
		onkeep: (name: string) => void;
		onremove: (name: string) => void;
		onclose: () => void;
	} = $props();

	let open = $state<string | null>(null);
	let name = $state('');
	const id = $props.id();

	function keep(event: SubmitEvent) {
		event.preventDefault();
		const wanted = name.trim();
		if (busy || wanted === '') return;
		if (backups.some((one) => one.name === wanted) && !confirm(`Já existe o backup "${wanted}". Substituir?`)) return;
		onkeep(wanted);
	}
</script>

<Dialog {isOpen} wide title="Backups" {onclose}>
	{#if !isLocked}
		<form onsubmit={keep}>
			<label for={id}>Guardar o texto que está no editor com o nome</label>
			<div class="keep">
				<input {id} type="text" maxlength="60" bind:value={name} autocomplete="off" />
				<button type="submit" class="button" aria-disabled={busy || name.trim() === ''}>Guardar</button>
			</div>
			<p class="message" role="status">{message}</p>
		</form>
	{/if}
	{#if backups.length === 0}<p>Nenhum backup ainda. A cada vez que você salva, a versão anterior fica guardada aqui: as cinco últimas.</p>{/if}
	<ul>
		{#each backups as one (one.name)}
			<li>
				<p><strong>{backupName(one.name)}</strong></p>
				<div class="buttons">
					<button type="button" class="button" aria-expanded={open === one.name} onclick={() => (open = open === one.name ? null : one.name)}>Comparar com o editor</button>
					<button type="button" class="button" onclick={() => onuse(one.text, one.name)}>{isLocked ? 'Ver o texto' : 'Pôr no editor'}</button>
					{#if !one.automatic && !isLocked}
						<button type="button" class="button quiet" onclick={() => !busy && confirm(`Apagar o backup "${one.name}"? Não dá para desfazer.`) && onremove(one.name)}>Apagar</button>
					{/if}
				</div>
				{#if open === one.name}
					<ContentDiff before={{ ...typed, text: one.text }} after={typed} nothing="É igual ao texto do editor." />
				{/if}
			</li>
		{/each}
	</ul>
	<div class="buttons"><button type="button" class="button" onclick={onclose}>Fechar</button></div>
</Dialog>

<style>
	label {
		font: 600 16px/24px var(--font-data);
	}
	.keep {
		display: flex;
		gap: var(--space-2);
		margin-top: var(--space-1);
	}
	input {
		flex: 1;
		min-width: 0;
		min-height: 44px;
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	.message {
		min-height: 48px;
		padding-top: var(--space-1);
		color: var(--ink-muted);
	}
	ul {
		margin: 0 0 var(--space-6);
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-2);
	}
</style>
