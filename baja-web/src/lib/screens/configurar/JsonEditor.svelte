<!--
	The text of a config, with numbered lines. Lines with a problem have a mark
	next to the number.

	A plain text field: the browser's own undo, search, selection and screen
	reader support all work, and the Tab key leaves it. Its size never changes;
	a long text scrolls inside it.
-->
<script lang="ts">
	import type { Problem } from './configApi.ts';

	let {
		text = $bindable(),
		problems,
		describedBy,
		isLocked = false
	}: {
		text: string;
		problems: Problem[];
		/** The id of what says how many problems there are. */
		describedBy: string;
		/** It can be read, searched and copied, and not changed. */
		isLocked?: boolean;
	} = $props();

	let field = $state<HTMLTextAreaElement>();
	let scrolled = $state(0);
	const id = $props.id();

	const lineCount = $derived(text.split('\n').length);
	const numbers = $derived(Array.from({ length: lineCount }, (_, index) => index + 1).join('\n'));
	/** Line => whether something in it stops the save. */
	const marks = $derived.by(() => {
		const marks: Record<number, boolean> = {};
		for (const { line, blocks } of problems) if (line !== null && line <= lineCount) marks[line] ||= blocks;
		return Object.entries(marks).map(([line, blocks]) => [Number(line), blocks] as const);
	});

	/** Selects a line and brings it to the middle. */
	export function goToLine(line: number) {
		if (!field) return;
		const lines = text.split('\n');
		const start = lines.slice(0, line - 1).reduce((length, one) => length + one.length + 1, 0);
		field.focus({ preventScroll: true });
		field.setSelectionRange(start, start + (lines[line - 1]?.length ?? 0));
		const height = parseFloat(getComputedStyle(field).lineHeight);
		field.scrollTop = Math.max(0, (line - 1) * height - field.clientHeight / 2);
		field.scrollLeft = 0;
	}

	export function focus() {
		field?.focus();
	}
</script>

<div class="editor">
	<label for={id}>Texto da configuração (JSON)</label>
	<div class="box">
		<div class="gutter" aria-hidden="true">
			<div class="moving" style:transform="translateY({-scrolled}px)">
				{#each marks as [line, blocks] (line)}<span class="mark" class:blocks style:--line={line - 1}>!</span>{/each}
				<pre>{numbers}</pre>
			</div>
		</div>
		<textarea
			{id}
			bind:this={field}
			bind:value={text}
			readonly={isLocked}
			onscroll={() => (scrolled = field?.scrollTop ?? 0)}
			aria-describedby={describedBy}
			wrap="off"
			spellcheck="false"
			autocomplete="off"
			autocapitalize="off"></textarea>
	</div>
</div>

<style>
	.editor {
		--line-height: 20px;
		display: flex;
		flex-direction: column;
		min-width: 0;
		height: 100%;
	}
	label {
		margin-bottom: var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	.box {
		display: flex;
		flex: 1;
		min-height: 0;
		overflow: hidden;
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	.box:focus-within {
		outline: 2px solid var(--focus);
		outline-offset: 1px;
	}
	.gutter {
		flex: none;
		width: 60px;
		overflow: hidden;
		border-right: 1px solid var(--line);
		background: var(--surface-sunken);
		color: var(--ink-faint);
	}
	.moving {
		position: relative;
		padding: var(--space-2) 0;
	}
	pre,
	textarea {
		margin: 0;
		font: 14px/var(--line-height) ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
		tab-size: 4;
	}
	pre {
		padding-right: var(--space-2);
		text-align: right;
	}
	.mark {
		position: absolute;
		top: calc(var(--space-2) + var(--line) * var(--line-height));
		left: 0;
		width: 100%;
		height: var(--line-height);
		padding-left: var(--space-1);
		background: var(--warn-soft);
		color: var(--warn);
		font: 700 14px/var(--line-height) var(--font-data);
	}
	.mark.blocks {
		background: var(--danger-soft);
		color: var(--danger);
	}
	textarea {
		flex: 1;
		min-width: 0;
		padding: var(--space-2);
		border: 0;
		background: transparent;
		color: var(--ink);
		resize: none;
		white-space: pre;
		overflow: auto;
	}
	textarea:focus {
		outline: none;
	}
	/* Smaller letters than 16px make a phone zoom in when the field is pressed. */
	@media (pointer: coarse) {
		.editor {
			--line-height: 24px;
		}
		pre,
		textarea {
			font-size: 16px;
		}
	}
</style>
