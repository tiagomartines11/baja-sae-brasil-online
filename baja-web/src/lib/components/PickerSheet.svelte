<!--
	A menu in our own style, used in place of the browser's dropdown.

	A button shows the current choice. Pressing it opens a panel with the
	grouped list of choices: on a phone it slides up from the bottom of the
	screen, on a wide screen it opens in the middle.

	The panel is a <dialog> opened with showModal(): the browser then keeps
	keyboard focus inside it, makes the page behind it inert, closes it on Esc
	and gives focus back to the button afterwards. That behaviour is the
	browser's, not ours.

	The open panel is also a step in the browser's history, so the phone's
	"back" button or gesture closes it instead of leaving the page.
-->
<script lang="ts">
	import { goto, pushState } from '$app/navigation';
	import { page } from '$app/state';
	import GroupedList, { type ListGroup } from './GroupedList.svelte';
	import { revealInside } from './revealInside.ts';

	let {
		name,
		label,
		selectedLabel,
		groups,
		selectedValue,
		addressFor
	}: {
		/** Which menu this is. Also used to tell the two menus apart in the history. */
		name: 'event' | 'result';
		/** Shown above the button and as the panel's title, such as "Evento". */
		label: string;
		/** The current choice, as text for the button. */
		selectedLabel: string;
		/** Null while the choices are loading. */
		groups: ListGroup[] | null;
		selectedValue: string | null;
		/** The page address that shows a given choice, such as "?evt=26BR". */
		addressFor: (value: string) => string;
	} = $props();

	let panel = $state<HTMLDialogElement>();
	let scrollingList = $state<HTMLElement>();

	const shouldBeOpen = $derived(page.state.openSheet === name);

	function open() {
		// Adds a history step for the open panel without changing the address.
		pushState('', { openSheet: name });
	}

	function close() {
		// Going back removes that history step, which closes the panel (below).
		history.back();
	}

	function choose(value: string) {
		// The new page REPLACES the panel's history step. "Back" then returns
		// to what was shown before, not to an open panel.
		// "reset: false" keeps the page where the visitor is.
		goto(addressFor(value), { reset: false, replaceState: true });
	}

	// Open or close the <dialog> to match the history step.
	$effect(() => {
		if (!panel) return;
		if (shouldBeOpen && !panel.open) {
			panel.showModal();
			// The page behind must not scroll while the panel is open.
			document.documentElement.style.overflow = 'hidden';
		} else if (!shouldBeOpen && panel.open) {
			panel.close();
			document.documentElement.style.overflow = '';
		}
	});

	// When the panel opens, make sure the current choice is in view.
	$effect(() => {
		if (!shouldBeOpen || groups === null || !scrollingList) return;
		const selected = scrollingList.querySelector<HTMLElement>('[aria-current="page"]');
		if (selected) revealInside(scrollingList, selected);
	});

	/** Esc: let our own close run, so the history step is removed too. */
	function closeOnEscape(event: Event) {
		event.preventDefault();
		close();
	}

	/** A press on the dimmed area around the panel lands on the <dialog> itself. */
	function closeIfPressedOutside(event: MouseEvent) {
		if (event.target === panel) close();
	}
</script>

<div class="field">
	<span class="label" id="{name}-picker-label">{label}</span>
	<button
		type="button"
		class="trigger"
		aria-labelledby="{name}-picker-label {name}-picker-value"
		aria-haspopup="dialog"
		disabled={groups === null}
		onclick={open}
	>
		<span id="{name}-picker-value" class="trigger-text">{selectedLabel}</span>
		<span class="chevron" aria-hidden="true"></span>
	</button>
</div>

<dialog
	bind:this={panel}
	class="panel"
	aria-labelledby="{name}-panel-title"
	oncancel={closeOnEscape}
	onclick={closeIfPressedOutside}
>
	<div class="panel-inner">
		<div class="panel-header">
			<h2 id="{name}-panel-title">{label}</h2>
			<button type="button" class="close" onclick={close} aria-label="Fechar">
				<span aria-hidden="true">×</span>
			</button>
		</div>
		<div class="panel-list" bind:this={scrollingList}>
			{#if groups !== null}
				<GroupedList {groups} {selectedValue} onSelect={choose} roomy />
			{/if}
		</div>
	</div>
</dialog>

<style>
	/* ---- The button that opens the panel ---- */
	.field {
		display: grid;
		gap: var(--space-1);
	}
	.label {
		color: var(--ink-muted);
		font: 600 13px/16px var(--font-data);
	}
	.trigger {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-3);
		width: 100%;
		height: var(--size-touch);
		padding: 0 var(--space-3);
		background: var(--surface);
		color: var(--ink);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		font: 600 16px/24px var(--font-data);
		text-align: left;
		cursor: pointer;
	}
	.trigger:hover:not(:disabled) {
		border-color: var(--ink-muted);
	}
	.trigger-text {
		min-width: 0;
		overflow: hidden;
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.chevron {
		flex: none;
		width: 8px;
		height: 8px;
		margin: 0 4px 4px;
		border-right: 2px solid var(--ink-muted);
		border-bottom: 2px solid var(--ink-muted);
		transform: rotate(45deg);
	}

	/* ---- The panel: a sheet at the bottom of a phone's screen ---- */
	.panel {
		/* Undo the browser's centred-box defaults: stick to the bottom edge. */
		position: fixed;
		inset: auto 0 0 0;
		width: 100%;
		max-width: none;
		max-height: 82dvh;
		margin: 0;
		padding: 0;
		border: 0;
		border-top: 1px solid var(--line-strong);
		border-radius: var(--radius-panel) var(--radius-panel) 0 0;
		background: var(--surface-raised);
		color: var(--ink);
		box-shadow: var(--shadow-overlay);
		overflow: hidden;
	}
	.panel::backdrop {
		background: rgba(5, 10, 18, 0.55);
	}
	.panel[open] {
		animation: slide-up 160ms ease-out;
	}
	@keyframes slide-up {
		from {
			transform: translateY(24px);
			opacity: 0;
		}
	}
	.panel-inner {
		display: flex;
		flex-direction: column;
		max-height: 82dvh;
	}
	.panel-header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		padding: var(--space-2) var(--space-2) var(--space-2) var(--space-4);
		border-bottom: 1px solid var(--line);
	}
	.panel-header h2 {
		font: 600 18px/24px var(--font-data);
	}
	.close {
		display: grid;
		place-items: center;
		width: var(--size-touch);
		height: var(--size-touch);
		border: 0;
		border-radius: var(--radius-control);
		background: transparent;
		color: var(--ink-muted);
		font: 400 28px/1 var(--font-body);
		cursor: pointer;
	}
	.close:hover {
		background: var(--action-soft);
		color: var(--ink);
	}
	.panel-list {
		min-height: 0;
		overflow-y: auto;
		overscroll-behavior: contain;
		/* The bottom padding clears the phone's home indicator. */
		padding: 0 var(--space-2) calc(var(--space-2) + env(safe-area-inset-bottom));
	}

	/* ---- On wider screens: a box in the middle instead of a bottom sheet ---- */
	@media (min-width: 600px) {
		.panel {
			inset: 0;
			width: 420px;
			margin: auto;
			border: 1px solid var(--line-strong);
			border-radius: var(--radius-panel);
		}
	}
</style>
