<!--
	The box where a formula is written. What is wrong is marked in the text, the
	bracket next to the cursor shows its pair, and "$" opens the list of names.

	A plain text field, so the browser's own undo, selection, keyboard and screen
	reader support work. The marks are painted by a copy of the text right behind
	it, with the same letters in the same places. The list lies over the page.
-->
<script lang="ts">
	import { tick } from 'svelte';
	import { bracketsAt, matching, nameAt, piecesOf, type Mark } from './formulaText.ts';
	import type { UsableName } from './provaModel.ts';

	let {
		id,
		value,
		marks,
		kind,
		names,
		describedBy,
		rows = 5,
		onchange,
		onuse
	}: {
		id: string;
		value: string;
		/** Where it is wrong. */
		marks: Mark[];
		kind: 'error' | 'warning';
		names: UsableName[];
		describedBy: string;
		rows?: number;
		onchange: (formula: string) => void;
		/** The person went into this box. */
		onuse?: () => void;
	} = $props();

	let field = $state<HTMLTextAreaElement>();
	let behind = $state<HTMLElement>();
	let list = $state<HTMLElement>();
	/** Null while the box is not the one being used. */
	let cursor = $state<number | null>(null);
	/** Where the "$" of the open list is; null while it is closed. */
	let openAt = $state<number | null>(null);
	let active = $state(0);
	let place = $state({ left: 0, top: null as number | null, bottom: null as number | null, height: 0 });

	const writing = $derived(openAt === null || cursor === null ? null : nameAt(value, cursor));
	const offered = $derived.by(() => {
		if (writing === null || writing.start !== openAt) return [];
		const found = matching(names, writing.typed);
		// Written whole, with no other to choose: nothing left to offer.
		return found.length === 1 && found[0].name === writing.typed ? [] : found;
	});
	const isOpen = $derived(offered.length > 0);
	const pieces = $derived(piecesOf(value, marks, kind, cursor === null ? null : bracketsAt(value, cursor), isOpen ? openAt : null));
	const isCut = $derived(marks.some((mark) => mark.length === 0));

	function look() {
		if (!field) return;
		const isUsed = document.activeElement === field && field.selectionStart === field.selectionEnd;
		cursor = isUsed ? field.selectionStart : null;
		if (cursor === null || nameAt(field.value, cursor)?.start !== openAt) openAt = null;
	}
	function typed() {
		if (!field) return;
		cursor = field.selectionStart;
		openAt = nameAt(field.value, cursor)?.start ?? null;
		active = 0;
		onchange(field.value);
	}

	/** Under the "$", or above it when there is no room (a phone's keyboard takes half of the screen). */
	function putList() {
		const anchor = behind?.querySelector('[data-anchor]')?.getBoundingClientRect();
		if (!anchor || !list) return;
		const view = window.visualViewport;
		const [top, bottom] = [view?.offsetTop ?? 0, (view?.offsetTop ?? 0) + (view?.height ?? window.innerHeight)];
		const [below, above] = [bottom - anchor.bottom - 12, anchor.top - top - 12];
		const isBelow = below >= 200 || below >= above;
		place = {
			left: Math.max(8, Math.min(anchor.left, document.documentElement.clientWidth - list.offsetWidth - 8)),
			top: isBelow ? anchor.bottom + 4 : null,
			bottom: isBelow ? null : window.innerHeight - anchor.top + 4,
			height: Math.max(96, Math.min(280, isBelow ? below : above))
		};
	}
	$effect(() => {
		if (!isOpen || !list) return;
		// Over everything, also outside of the panel, which cuts what does not fit.
		if (!list.matches(':popover-open')) list.showPopover?.();
		putList();
		const again = () => putList();
		window.addEventListener('scroll', again, true);
		window.visualViewport?.addEventListener('resize', again);
		return () => {
			window.removeEventListener('scroll', again, true);
			window.visualViewport?.removeEventListener('resize', again);
		};
	});

	function choose(index: number) {
		if (!field || writing === null) return;
		// Taken first: closing the list empties `writing`.
		const { start, end } = writing;
		const text = `$${offered[index].name}`;
		field.setRangeText(text, start, end, 'end');
		openAt = null;
		cursor = start + text.length;
		onchange(field.value);
	}
	async function pressed(event: KeyboardEvent) {
		if (!isOpen || event.isComposing) return;
		if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
			event.preventDefault();
			active = (active + (event.key === 'ArrowDown' ? 1 : offered.length - 1)) % offered.length;
			await tick();
			const row = list?.children[active] as HTMLElement | undefined;
			// Inside the list only: the page stays where it is.
			if (list && row) list.scrollTop = Math.min(row.offsetTop, Math.max(list.scrollTop, row.offsetTop + row.offsetHeight - list.clientHeight));
		} else if (event.key === 'Enter' || event.key === 'Tab') {
			if (event.shiftKey) return;
			event.preventDefault();
			choose(Math.min(active, offered.length - 1));
		} else if (event.key === 'Escape') {
			event.preventDefault();
			openAt = null;
		}
	}

	/** Writes at the cursor. "|" is where the cursor ends up. */
	export function insert(what: string) {
		if (!field) return;
		const [before, after = ''] = what.split('|');
		field.focus();
		field.setRangeText(before + after, field.selectionStart, field.selectionEnd, 'end');
		field.setSelectionRange(field.selectionEnd - after.length, field.selectionEnd - after.length);
		openAt = null;
		onchange(field.value);
	}
	/** Writes the formula anew, from what it is and what is chosen in it. */
	export function edit(by: (formula: string, start: number, end: number) => { text: string; start: number; end: number }) {
		if (!field) return;
		const { text, start, end } = by(field.value, field.selectionStart, field.selectionEnd);
		field.focus();
		field.value = text;
		field.setSelectionRange(start, end);
		openAt = null;
		onchange(text);
	}
	/** Chooses what is marked, or puts the cursor at the end, and brings it to where it can be seen. */
	export async function goTo({ start, length }: Mark) {
		if (!field) return;
		field.focus();
		field.setSelectionRange(start, start + length);
		await tick();
		let at = 0;
		const place = pieces.findIndex((piece) => (at += piece.text.length) > start);
		const mark = behind?.children[place === -1 ? pieces.length : place] as HTMLElement | undefined;
		if (mark) field.scrollTop = Math.max(0, mark.offsetTop - field.clientHeight / 3);
	}
	export function focus() {
		field?.focus();
	}
</script>

<svelte:document onselectionchange={look} />
<div class="box">
	<div class="behind" bind:this={behind} aria-hidden="true">
		<!-- Painted anew each time: letters that slide would count as the page moving. -->
		{#key pieces}{#each pieces as piece, index (index)}{#if piece.mark !== ''}<mark class={piece.mark} data-anchor={piece.isAnchor || undefined}>{piece.text}</mark>{:else}<span class:bracket={piece.isBracket} data-anchor={piece.isAnchor || undefined}>{piece.text}</span>{/if}{/each}{#if isCut}<mark class={kind}>&nbsp;</mark>{/if}<!-- A last line that is empty has its height too. -->&#8203;{/key}
	</div>
	<textarea
		{id}
		bind:this={field}
		{rows}
		spellcheck="false"
		autocomplete="off"
		autocapitalize="off"
		{value}
		oninput={typed}
		onkeydown={pressed}
		onfocus={() => (look(), onuse?.())}
		onblur={() => ((cursor = null), (openAt = null))}
		onscroll={() => behind && field && (behind.scrollTop = field.scrollTop)}
		aria-describedby={describedBy}
		aria-invalid={kind === 'error' && marks.length > 0}
		aria-autocomplete="list"
		aria-controls={isOpen ? `${id}-names` : undefined}
		aria-activedescendant={isOpen ? `${id}-name-${active}` : undefined}
	></textarea>
</div>
{#if isOpen}
	<ul
		bind:this={list}
		id="{id}-names"
		role="listbox"
		aria-label="Nomes que pode usar"
		popover="manual"
		style:left="{place.left}px"
		style:top={place.top === null ? 'auto' : `${place.top}px`}
		style:bottom={place.bottom === null ? 'auto' : `${place.bottom}px`}
		style:max-height="{place.height}px"
	>
		{#each offered as { name, help, value: now }, index (name)}
			<!-- The keyboard chooses from the box, which never loses the focus. -->
			<!-- svelte-ignore a11y_click_events_have_key_events -->
			<li id="{id}-name-{index}" role="option" aria-selected={index === active} onmousedown={(event) => event.preventDefault()} onclick={() => choose(index)}>
				<strong>${name}</strong><span class="now">{now}</span><span class="help">{help}</span>
			</li>
		{/each}
	</ul>
{/if}

<style>
	.box {
		position: relative;
	}
	.behind,
	textarea {
		margin: 0;
		padding: var(--space-2) var(--space-3);
		border: 1px solid transparent;
		border-radius: var(--radius-control);
		font: 15px/22px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
		letter-spacing: normal;
		tab-size: 4;
		white-space: pre-wrap;
		overflow-wrap: break-word;
		scrollbar-gutter: stable;
	}
	.behind {
		position: absolute;
		inset: 0;
		overflow: hidden;
		background: var(--surface);
		color: transparent;
	}
	textarea {
		position: relative;
		display: block;
		width: 100%;
		overflow-y: auto;
		border-color: var(--line-strong);
		background: transparent;
		color: var(--ink);
		resize: vertical;
	}
	mark {
		border-radius: 2px;
		color: transparent;
	}
	mark.error {
		background: var(--danger-soft);
		box-shadow: 0 2px 0 var(--danger);
	}
	mark.warning {
		background: var(--warn-soft);
		box-shadow: 0 2px 0 var(--warn);
	}
	.bracket {
		border-radius: 2px;
		background: var(--action-soft);
		box-shadow: 0 0 0 1px var(--action);
	}
	ul {
		position: fixed;
		inset: auto;
		z-index: 40;
		width: min(420px, calc(100vw - 16px));
		margin: 0;
		padding: 0;
		overflow-y: auto;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		box-shadow: 0 8px 24px rgb(0 0 0 / 0.25);
		list-style: none;
	}
	li {
		display: grid;
		grid-template-columns: minmax(0, 1fr) auto;
		gap: 0 var(--space-3);
		padding: var(--space-1) var(--space-3);
		border-bottom: 1px solid var(--line);
		cursor: pointer;
	}
	li:hover {
		background: var(--row-hover);
	}
	li[aria-selected='true'] {
		background: var(--action-soft);
		box-shadow: inset 4px 0 0 var(--action);
	}
	strong {
		font: 600 14px/20px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
		overflow-wrap: anywhere;
	}
	.now,
	.help {
		overflow: hidden;
		min-height: 20px;
		font: 500 14px/20px var(--font-data);
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	.now {
		max-width: 160px;
	}
	.help {
		grid-column: 1 / -1;
		color: var(--ink-muted);
	}
	/* Smaller letters than 16px make a phone zoom in when the field is pressed. */
	@media (pointer: coarse) {
		.behind,
		textarea {
			font-size: 16px;
		}
	}
</style>
