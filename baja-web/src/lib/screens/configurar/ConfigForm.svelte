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
		onlive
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
	} = $props();

	let editor = $state<JsonEditor>();
	let drawn = $state<ProvaEditor | ResultadoEditor>();
	const oldPages = $derived(`${siblingSite('juiz', browser ? window.location : null)}/${event}`);
	/** The help on what each config may have, which the old pages use too. */
	const help = $derived(`${oldPages}/ajuda_${kind}.php`);
	const id = $props.id();

	/** Kept in the list after being unticked, so that no choice disappears under the pointer. */
	let missing = $state<string[]>([]);
	$effect.pre(() => {
		const unknown = provas.filter((prova) => !missing.includes(prova) && !eventProvas.some((one) => one.id === prova));
		if (unknown.length > 0) missing = [...missing, ...unknown];
	});
	/** Those of the event, and any other the config names: a prova that was deleted is shown, not dropped. */
	const choices = $derived([
		...eventProvas.map((prova) => ({ id: prova.id, label: `${prova.id} · ${prova.name}` })),
		...missing.map((prova) => ({ id: prova, label: `${prova} (não existe neste evento)` }))
	]);
	/** The others keep their place: a prova ticked and unticked again changes nothing. */
	function tick(prova: string, isOn: boolean) {
		provas = isOn ? [...provas, prova] : provas.filter((one) => one !== prova);
	}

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
			<input id="{id}-name" type="text" maxlength="45" bind:value={name} aria-describedby="{id}-name-error" aria-invalid={nameError !== ''} autocomplete="off" />
			<p class="error" id="{id}-name-error">{nameError}</p>
		</div>
		{#if kind === 'resultado'}
			<fieldset>
				<legend>Provas que ele lê</legend>
				<div class="provas">
					{#each choices as prova (prova.id)}
						<label><input type="checkbox" checked={provas.includes(prova.id)} onchange={(event) => tick(prova.id, event.currentTarget.checked)} /> {prova.label}</label>
					{/each}
				</div>
			</fieldset>
		{/if}
	</div>
{/if}
{#if kind === 'prova'}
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
{:else if kind === 'resultado'}
	<ResultadoEditor bind:this={drawn} {event} bind:text bind:provas {eventProvas} {problems} {checked} {note} preview={preview as ResultadoPreview | null} {ask} {onlive} summaryId="{id}-summary" />
{:else}
	<div class="work">
		<div class="text"><JsonEditor bind:this={editor} bind:text problems={problems ?? []} describedBy="{id}-summary" /></div>
		<div class="found"><Problems {problems} {note} summaryId="{id}-summary" online={goToLine} /></div>
	</div>
{/if}
<p class="hint"><a href={help} target="_blank" rel="noopener">Ajuda: o que pode ter no texto</a> (abre em outra aba)</p>
<p class="hint">O banco de dados guarda os itens de cada {'{ }'} em uma ordem dele, então ao reabrir eles podem estar em outra ordem. O resultado é o mesmo.</p>

<style>
	.fields {
		display: grid;
		gap: var(--space-4);
		margin-bottom: var(--space-2);
	}
	.fields label,
	legend {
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
	fieldset {
		min-width: 0;
		margin: 0 0 var(--space-3);
		padding: 0;
		border: 0;
	}
	.provas {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-4);
	}
	.provas label {
		display: flex;
		align-items: center;
		gap: var(--space-2);
		min-height: 44px;
		font-weight: 500;
	}
	.provas input {
		width: 20px;
		height: 20px;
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
