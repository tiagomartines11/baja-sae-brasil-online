<!-- One block of the rules: its place in the order, the buttons to change it, and room for what is wrong with it. -->
<script lang="ts">
	import { tick, type Snippet } from 'svelte';
	import type { RulesEditor } from '../rulesEditor.svelte.ts';

	let {
		editor,
		list,
		blockKey,
		index,
		title,
		children
	}: { editor: RulesEditor; list: 'eligibility' | 'priorities' | 'tie_breakers'; blockKey: string; index: number; title: string; children?: Snippet } = $props();

	const isFirst = $derived(index === 0);
	const isLast = $derived(index === editor[list].length - 1);
	const error = $derived(editor.errors[blockKey]);

	/** The button stays under the finger of who presses it with the keyboard: moving a card takes the focus from it. */
	async function move(event: MouseEvent, by: -1 | 1) {
		const button = event.currentTarget as HTMLButtonElement;
		editor.move(list, blockKey, by);
		await tick();
		button.focus();
	}

	/** The button goes away with its card: the list it was in takes the focus. */
	async function remove(event: MouseEvent) {
		const blocks = (event.currentTarget as HTMLElement).closest('ol');
		editor.remove(list, blockKey);
		await tick();
		blocks?.focus();
	}
</script>

<li data-place={blockKey} tabindex="-1" class:wrong={error !== undefined}>
	<div class="head">
		<h4>{index + 1}. {title}</h4>
		<div class="moves">
			<!-- aria-disabled, and not disabled: the button keeps the focus when the card gets to the end. -->
			<button type="button" class="button quiet" aria-disabled={isFirst} onclick={(event) => move(event, -1)}>Subir<span class="visually-hidden"> {title}</span></button>
			<button type="button" class="button quiet" aria-disabled={isLast} onclick={(event) => move(event, 1)}>Descer<span class="visually-hidden"> {title}</span></button>
			<button type="button" class="button quiet" onclick={remove}>Tirar<span class="visually-hidden"> {title}</span></button>
		</div>
	</div>
	{@render children?.()}
	<p class="error" role="status">{error ?? ''}</p>
</li>

<style>
	li {
		padding: var(--space-3) var(--space-4) 0;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	.wrong {
		border-color: var(--danger);
	}
	.head {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
	}
	h4 {
		flex: 1 1 180px;
		margin: 0;
		font: 600 17px/24px var(--font-data);
		overflow-wrap: anywhere;
	}
	/* Together, also when they go below a long name. */
	.moves {
		display: flex;
	}
	.moves button:first-child {
		margin-left: calc(-1 * var(--space-3));
	}
	.moves button {
		padding: 0 var(--space-3);
	}
	[aria-disabled='true'] {
		opacity: 0.45;
		cursor: default;
	}
	/* Two lines, whether something is wrong or not. */
	.error {
		min-height: 48px;
		padding: var(--space-1) 0;
		color: var(--danger);
		font: 600 15px/20px var(--font-data);
	}
</style>
