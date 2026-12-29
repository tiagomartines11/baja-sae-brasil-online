<!-- What a round asks people after the selection, with its deadlines. -->
<script lang="ts">
	import Notice from '#lib/components/Notice.svelte';
	import { counted } from '../rounds.ts';
	import { deadlineLine, ITEM_KIND, type ItemKind, type SetupItem, type SetupRound } from '../setup.ts';
	import SetupItemDialog from './SetupItemDialog.svelte';

	let { program, round, onsaved }: { /** Its code. */ program: string; round: SetupRound; onsaved: (round: SetupRound) => void } = $props();
	let open = $state.raw<{ item: SetupItem | null; kind?: ItemKind } | null>(null);
	const hasConfirmation = $derived(round.items.some(({ kind, is_active }) => kind === 'confirmacao' && is_active));

	function closed(saved: SetupRound | null) {
		open = null;
		if (saved !== null) onsaved(saved);
	}
	const goingLine = ({ done, to_do }: SetupItem) => (done + to_do === 0 ? '' : ` ${counted(done, 'pessoa fez', 'pessoas fizeram')}, ${to_do === 1 ? 'falta 1' : `faltam ${to_do}`}.`);
</script>

{#if !hasConfirmation}
	<div class="missing">
		<Notice kind="warn" title="Falta o item “Confirmar presença”">Sem ele, a seleção não roda.</Notice>
		{#if round.may_change}<button type="button" class="button" onclick={() => (open = { item: null, kind: 'confirmacao' })}>Adicionar “Confirmar presença”</button>{/if}
	</div>
{/if}
<ul>
	{#each round.items as item (item.id)}
		<li class:off={!item.is_active}>
			<div>
				<strong>{item.name}{#if !item.is_active}&nbsp;(desligado){/if}</strong>
				<span>{ITEM_KIND[item.kind].name}{#if item.form !== null}: {item.form}{:else if item.text !== null}: {item.text}{/if}. {deadlineLine(item)}{goingLine(item)}</span>
			</div>
			{#if round.may_change}<button type="button" class="button" onclick={() => (open = { item })}>Mudar<span class="visually-hidden"> {item.name}</span></button>{/if}
		</li>
	{:else}<li>Nada ainda.</li>{/each}
</ul>
{#if round.may_change}<button type="button" class="button" onclick={() => (open = { item: null })}>Adicionar outro item</button>{/if}

{#if open !== null}<SetupItemDialog {program} {round} item={open.item} kind={open.kind} onclose={closed} />{/if}

<style>
	.missing {
		display: grid;
		justify-items: start;
		gap: var(--space-3);
		margin-bottom: var(--space-4);
	}
	ul {
		margin: 0 0 var(--space-4);
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-2) 0;
		border-top: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	strong,
	li div span {
		display: block;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	li div span,
	.off strong {
		color: var(--ink-muted);
	}
	li div span {
		font-size: 15px;
	}
	li .button {
		flex: none;
	}
</style>
