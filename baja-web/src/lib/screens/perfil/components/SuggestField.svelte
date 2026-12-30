<!--
	A course or a school, with names to choose from while they type. A name that
	is in no list is as good as any other: the list only saves typing, and keeps
	"UFSC" and "Univ. Fed. de Santa Catarina" from being two schools.

	The list lies over the page, so nothing moves when it comes. When it does not
	come, this is a plain field.
-->
<script lang="ts">
	import { session } from '#lib/session/session.svelte.ts';
	import type { CardDraft } from '../cardDraft.svelte.ts';
	import FieldFrame from './FieldFrame.svelte';

	let {
		draft,
		path,
		label,
		about,
		maxlength,
		isOptional = false
	}: { draft: CardDraft; path: string; label: string; about: 'course' | 'school'; maxlength: number; isOptional?: boolean } = $props();

	/** They stopped typing for this long: not a request for each letter. */
	const PAUSE_MS = 200;
	/** The server does not search for more letters than these. */
	const LONGEST = 100;
	const value = $derived(draft.read(path) as string);
	let names = $state.raw<string[]>([]);
	/** The one the arrows are on. -1: none, and Enter means what it always does. */
	let at = $state(-1);
	let timer: ReturnType<typeof setTimeout> | undefined;
	let newest = 0;

	function close() {
		clearTimeout(timer);
		newest++; // what is still on its way comes too late
		names = [];
		at = -1;
	}
	function type(text: string) {
		draft.write(path, text);
		clearTimeout(timer);
		if (text.trim().length < 2 || text.length > LONGEST) return close();
		timer = setTimeout(() => void ask(text), PAUSE_MS);
	}
	async function ask(text: string) {
		const request = ++newest;
		const found = await session.send<{ names: string[] }>('POST', '/profile/suggestions', { field: about, text }).catch(() => ({ names: [] }));
		if (request !== newest) return;
		names = found.names.filter((name) => name !== text);
		at = -1;
	}
	function choose(name: string) {
		draft.write(path, name);
		close();
	}
	function press(event: KeyboardEvent) {
		if (names.length === 0) return;
		if (event.key === 'ArrowDown') at = at === names.length - 1 ? 0 : at + 1;
		else if (event.key === 'ArrowUp') at = at <= 0 ? names.length - 1 : at - 1;
		else if (event.key === 'Enter' && at >= 0) choose(names[at]);
		else if (event.key === 'Escape') close();
		else return;
		event.preventDefault();
	}
	$effect(() => close);
</script>

<FieldFrame {draft} {path} {label} {isOptional}>
	{#snippet children({ id, describedBy, isWrong })}
		<div class="field">
			<input
				{id}
				class="input"
				type="text"
				role="combobox"
				autocomplete="off"
				{maxlength}
				aria-autocomplete="list"
				aria-expanded={names.length > 0}
				aria-controls="{id}-names"
				aria-activedescendant={at < 0 ? undefined : `${id}-name-${at}`}
				aria-describedby={describedBy}
				aria-invalid={isWrong}
				{value}
				oninput={(event) => type(event.currentTarget.value)}
				onkeydown={press}
				onblur={() => {
					close();
					draft.leave(path);
				}}
			/>
			<ul id="{id}-names" role="listbox" aria-label="Sugestões" hidden={names.length === 0}>
				{#each names as name, index (name)}
					<!-- The keyboard stays in the field (press): the options are only for the finger and the mouse. -->
					<!-- svelte-ignore a11y_click_events_have_key_events -->
					<li id="{id}-name-{index}" role="option" aria-selected={index === at} onpointerdown={(event) => event.preventDefault()} onmousedown={(event) => event.preventDefault()} onclick={() => choose(name)}>{name}</li>
				{/each}
			</ul>
		</div>
	{/snippet}
</FieldFrame>

<style>
	.field {
		position: relative;
	}
	ul {
		position: absolute;
		z-index: 2;
		top: 100%;
		right: 0;
		left: 0;
		max-height: 264px;
		margin: 2px 0 0;
		padding: 0;
		overflow-y: auto;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		box-shadow: 0 4px 12px rgb(0 0 0 / 0.16);
		list-style: none;
	}
	li {
		min-height: 44px;
		padding: 10px var(--space-3);
		overflow-wrap: anywhere;
		cursor: pointer;
	}
	li:hover,
	li[aria-selected='true'] {
		background: var(--action-soft);
	}
</style>
