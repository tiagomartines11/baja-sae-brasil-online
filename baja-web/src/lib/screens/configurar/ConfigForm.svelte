<!--
	What is typed of a config: its name, a resultado's provas, and the text,
	with what the last check found next to it. The same for one that exists
	and for a new one.
-->
<script lang="ts">
	import { browser } from '$app/env';
	import { siblingSite } from '#lib/site/siblingSites.ts';
	import type { ConfigPage, Kind, Problem } from './configApi.ts';
	import type { Ask, Checked } from './liveCheck.svelte.ts';
	import ProvaEditor from './ProvaEditor.svelte';
	import type { Preview } from './provaModel.ts';
	import ProvasRead from './ProvasRead.svelte';
	import ResultadoEditor from './ResultadoEditor.svelte';
	import type { ResultadoPreview } from './resultadoModel.ts';
	import JsonEditor from './JsonEditor.svelte';
	import Problems from './Problems.svelte';

	let {
		event,
		kind,
		id: code,
		name = $bindable(),
		provas = $bindable(),
		text = $bindable(),
		eventProvas,
		problems,
		checked,
		note,
		nameError,
		preview,
		ask,
		onlive,
		isLocked = false
	}: {
		event: string;
		kind: Kind;
		/** Null for a new one. */
		id: string | null;
		name: string;
		provas: string[];
		text: string;
		/** What a resultado can read. */
		eventProvas: { id: string; name: string }[];
		/** Null before the first check. */
		problems: Problem[] | null;
		/** What they are about. */
		checked: Checked | null;
		note: string;
		nameError: string;
		/** For a prova and a resultado: what the editor shows next to it, of that kind, and how it asks while somebody types. */
		preview: ConfigPage['preview'];
		ask: Ask;
		onlive: (problems: Problem[], about: Checked) => void;
		/** Only to read. A prova and a resultado then show their text, without the forms that change it. */
		isLocked?: boolean;
	} = $props();

	let editor = $state<JsonEditor>();
	let drawn = $state<ProvaEditor | ResultadoEditor>();
	const oldPages = $derived(`${siblingSite('juiz', browser ? window.location : null)}/${event}`);
	/** The help on what each config may have, which the old pages use too. */
	const help = $derived(`${oldPages}/ajuda_${kind}.php`);
	const id = $props.id();

	const goToLine = (line: number) => editor?.goToLine(line);
	export function goToProblem(problem: Problem) {
		if (drawn) drawn.goToProblem(problem);
		else if (problem.line !== null) goToLine(problem.line);
	}
	export function focusText() {
		if (drawn) void drawn.focusText();
		else editor?.focus();
	}
</script>

{#if kind !== 'menu'}
	<div class="fields">
		<div>
			<label for="{id}-name">Nome</label>
			<input id="{id}-name" type="text" maxlength="45" readonly={isLocked} bind:value={name} aria-describedby="{id}-name-error" aria-invalid={nameError !== ''} autocomplete="off" />
			<p class="error" id="{id}-name-error">{nameError}</p>
		</div>
		{#if kind === 'resultado'}<ProvasRead bind:provas {eventProvas} {isLocked} />{/if}
	</div>
{/if}
{#if kind === 'prova' && !isLocked}
	<ProvaEditor
		bind:this={drawn}
		bind:text
		{problems}
		{checked}
		{note}
		preview={preview as Preview | null}
		{ask}
		{onlive}
		summaryId="{id}-summary"
		countingPage={code === null ? null : `${oldPages}/contagem.php?p=${code}`}
	/>
{:else if kind === 'resultado' && !isLocked}
	<ResultadoEditor bind:this={drawn} {event} bind:text bind:provas {eventProvas} {problems} {checked} {note} preview={preview as ResultadoPreview | null} {ask} {onlive} summaryId="{id}-summary" />
{:else}
	<div class="work">
		<div class="text"><JsonEditor bind:this={editor} bind:text {isLocked} problems={problems ?? []} describedBy="{id}-summary" /></div>
		<div class="found"><Problems {problems} {note} summaryId="{id}-summary" online={goToLine} /></div>
	</div>
{/if}
<p class="hint"><a href={help} target="_blank" rel="noopener">Ajuda: o que pode ter no texto</a> (abre em outra aba)</p>
<p class="hint">O banco de dados guarda os itens de cada {'{ }'} em uma ordem dele, então ao reabrir eles podem estar em outra ordem. O resultado é o mesmo.</p>

<style>
	.fields {
		display: grid;
		margin-bottom: var(--space-2);
	}
	.fields label {
		font: 600 16px/24px var(--font-data);
	}
	input[type='text'] {
		display: block;
		width: 100%;
		max-width: 480px;
		min-height: 44px;
		margin-top: var(--space-1);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	/* Room for the message is always there. */
	.error {
		min-height: 24px;
		color: var(--danger);
		font-size: 15px;
	}
	.work {
		display: grid;
		gap: var(--space-4);
	}
	.text {
		height: max(360px, 60svh);
		min-width: 0;
	}
	.found {
		height: 280px;
		min-width: 0;
	}
	@media (min-width: 960px) {
		.work {
			grid-template-columns: minmax(0, 1fr) 380px;
		}
		.found {
			height: auto;
			min-height: 0;
			/* As tall as the text next to it, however long the list. */
			contain: size;
		}
	}
	.hint {
		margin-top: var(--space-2);
		color: var(--ink-muted);
		font-size: 14px;
	}
	.hint a {
		color: var(--link);
	}
</style>
