<!--
	The items of one person, and what HR writes down about them: a shirt handed
	over, a document that came back, another deadline.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { standing, updated, type PersonItem, type PersonItems } from '../items.ts';
	import { API } from '../words.ts';
	import DeadlineDialog from './DeadlineDialog.svelte';
	import DocumentDialog from './DocumentDialog.svelte';

	let { program, round, person, name, items, onchanged }: { program: string; round: number; person: number; name: string; items: PersonItem[]; /** Without it, only to read: no box, no button. */ onchanged?: (items: PersonItem[]) => void } = $props();
	let open = $state.raw<{ item: PersonItem; what: 'document' | 'deadline' } | null>(null);
	/** The one being ticked now. */
	let busy = $state<number | null>(null);
	let failed = $state('');

	async function save(what: string, item: PersonItem, body: Record<string, unknown>) {
		const now = await session.send<PersonItems>('POST', `${API}/round/items/${what}?prog=${program}`, { round, person, item: item.id, seen: item.mark, ...body });
		onchanged?.(updated(items, now.items));
	}

	/** One press for each shirt handed over. When it was not saved, the box goes back and a dialog says why. */
	async function tick(event: Event & { currentTarget: HTMLInputElement }, item: PersonItem) {
		const box = event.currentTarget;
		const done = box.checked;
		if (busy !== null) {
			box.checked = !done;
			return;
		}
		busy = item.id;
		try {
			await save('mark', item, { done });
		} catch (cause) {
			box.checked = !done;
			failed = cause instanceof ApiError ? cause.message : 'Não deu certo. Tente de novo em instantes.';
		} finally {
			busy = null;
		}
	}
</script>

<div class="items" class:to-read={onchanged === undefined}>
	{#each items as item (item.id)}
		<div class="item">
			<div class="about">
				{#if item.kind === 'equipe' && onchanged !== undefined}
					<label class="choice"><input type="checkbox" checked={item.is_done} aria-busy={busy === item.id} onchange={(event) => tick(event, item)} /><span>{item.name}<span class="visually-hidden">: {name}</span></span></label>
				{:else}
					<strong>{item.name}</strong>
					<!-- Written anew, so that no text slides. -->
					{#key item.mark}<span class="standing" class:late={item.is_late} class:good={item.is_done}>{standing(item)}</span>{/key}
				{/if}
			</div>
			{#if onchanged !== undefined}
				<div class="buttons">
					{#if item.kind === 'documento'}<button type="button" class="button" onclick={() => (open = { item, what: 'document' })}>Anotar<span class="visually-hidden"> {item.name} de {name}</span></button>{/if}
					{#if item.kind !== 'equipe'}<button type="button" class="button" aria-disabled={item.is_done} onclick={() => !item.is_done && (open = { item, what: 'deadline' })}>Mudar prazo<span class="visually-hidden"> de {item.name} para {name}</span></button>{/if}
				</div>
			{/if}
		</div>
	{/each}
</div>

{#if open !== null}
	{@const { item, what } = open}
	{#if what === 'document'}<DocumentDialog {name} {item} save={(body) => save('document', item, body)} onclose={() => (open = null)} />
	{:else}<DeadlineDialog {name} {item} save={(deadline) => save('deadline', item, { deadline })} onclose={() => (open = null)} />{/if}
{/if}
{#if failed !== ''}<ConfirmDialog title="Nada foi salvo" cancelLabel="Fechar" onclose={() => (failed = '')}><p>{failed}</p></ConfirmDialog>{/if}

<style>
	.item {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-2) var(--space-4);
		padding: var(--space-2) 0;
	}
	.item + .item {
		border-top: 1px dashed var(--line);
	}
	.about {
		flex: 1 1 240px;
		min-width: 0;
	}
	strong {
		display: block;
		font: 600 15px/22px var(--font-data);
	}
	.standing {
		display: block;
		/* Two lines, whatever it says. */
		min-height: 44px;
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.to-read .standing {
		min-height: 0;
	}
	.late {
		color: var(--warn);
	}
	.good {
		color: var(--ok);
	}
	.buttons {
		display: flex;
		gap: var(--space-2);
	}
</style>
