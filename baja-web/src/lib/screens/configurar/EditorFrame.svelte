<!--
	What the editors of a prova and of a resultado have in common: the views of
	the one text, "Desfazer", why a view cannot be drawn, and the places of the
	list, of the settings of what is chosen in it, and of the JSON.

	Every place has its height from the start, and scrolls inside: nothing on
	the page moves with an answer of the server.
-->
<script lang="ts" generics="View extends string">
	import { tick, type Snippet } from 'svelte';
	import type { Problem } from './configApi.ts';
	import JsonEditor from './JsonEditor.svelte';
	import type { JsonDocument } from './jsonEdit.ts';
	import ViewButtons from './ViewButtons.svelte';

	let {
		views,
		view = $bindable(),
		json,
		isDrawn,
		notThis,
		problems,
		summaryId,
		canUndo,
		listLabel,
		settingsLabel,
		ontext,
		onundo,
		extra,
		list,
		settings,
		side
	}: {
		/** Those drawn from the text. "JSON" comes after them. */
		views: [View, string][];
		view: View | 'json';
		json: JsonDocument;
		/** Whether the text can be drawn as something else than JSON. */
		isDrawn: boolean;
		/** What to say of a text that is right as JSON and still cannot be drawn. Whole sentences. */
		notThis: string;
		problems: Problem[];
		summaryId: string;
		canUndo: boolean;
		listLabel: string;
		settingsLabel: string;
		ontext: (text: string) => void;
		onundo: () => void;
		/** Something more next to "Desfazer". */
		extra?: Snippet;
		list: Snippet;
		settings: Snippet;
		/** Beside them all, on a wide screen. */
		side?: Snippet;
	} = $props();

	let editor = $state<JsonEditor>();
	const names = $derived(new Intl.ListFormat('pt-BR').format(views.map(([, name]) => `"${name}"`)));

	const lock = $derived.by(() => {
		if (isDrawn) return '';
		const after = `${names} ${views.length === 1 ? 'volta' : 'voltam'} quando isso for corrigido.`;
		if (json.errorLine !== null) return `O JSON tem um erro na linha ${json.errorLine}. ${after}`;
		if (json.duplicates.length > 0) return `"${json.duplicates[0].name}" aparece duas vezes no mesmo lugar (linha ${json.duplicates[0].line}). ${after}`;
		return notThis;
	});

	/** Why the views are not there; '' when they are. */
	export const lockText = () => lock;
	export async function goToLine(line: number) {
		view = 'json';
		await tick();
		editor?.goToLine(line);
	}
	export function focusJson() {
		editor?.focus();
	}
</script>

<div class="bar">
	<ViewButtons label="Como ver a configuração" views={[...views.map(([key, name]) => ({ key, name, isDisabled: !isDrawn && view !== key })), { key: 'json', name: 'JSON' }]} chosen={view} onchoose={(key) => (view = key)} />
	<button type="button" class="button" disabled={!canUndo} onclick={onundo}>Desfazer</button>
	{#if isDrawn}{@render extra?.()}{/if}
	<p class="lock" role="status">{lock}</p>
</div>

<div class="work" class:json={view === 'json'} class:parts={view !== 'json'} class:withSide={side !== undefined}>
	{#if view === 'json'}
		<div class="column text"><JsonEditor bind:this={editor} bind:text={() => json.text, ontext} {problems} describedBy={summaryId} /></div>
	{:else if !isDrawn}
		<div class="column text">
			<p>{lock}</p>
			<p class="gap"><button type="button" class="button" onclick={() => goToLine(json.errorLine ?? json.duplicates[0]?.line ?? 1)}>Ver no JSON</button></p>
		</div>
	{:else}
		<section class="column" aria-label={listLabel}>{@render list()}</section>
		<!-- tabindex: with the keyboard alone, it must scroll too. -->
		<!-- svelte-ignore a11y_no_noninteractive_tabindex -->
		<section class="column scrolls" aria-label={settingsLabel} tabindex="0">{@render settings()}</section>
	{/if}
	{#if side}<div class="column">{@render side()}</div>{/if}
</div>

<style>
	.bar {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-4);
		margin-bottom: var(--space-3);
	}
	/* Two lines, always there. */
	.lock {
		flex: 1 1 280px;
		min-height: 48px;
		align-content: center;
		color: var(--danger);
	}
	.work {
		display: grid;
		gap: var(--space-4);
	}
	.column {
		display: flex;
		flex-direction: column;
		min-width: 0;
		height: 560px;
	}
	.column.text {
		height: max(360px, 60svh);
	}
	/* Room for the focus ring of what is inside. */
	.scrolls {
		display: block;
		padding: 2px var(--space-2) var(--space-4) 2px;
		overflow-y: auto;
		scrollbar-gutter: stable;
	}
	.gap {
		margin-top: var(--space-3);
	}
	@media (min-width: 720px) {
		.parts {
			grid-template-columns: repeat(2, minmax(0, 1fr));
		}
	}
	@media (min-width: 1100px) {
		.parts.withSide {
			grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr) minmax(320px, 0.9fr);
		}
		.json.withSide {
			grid-template-columns: minmax(0, 1fr) 400px;
		}
		.withSide .column,
		.withSide .column.text {
			height: max(480px, 66svh);
		}
	}
</style>
