<!-- "Fórmulas prontas": choose one, answer its questions, and see the formula before it goes to the prova. -->
<script lang="ts">
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import { GROUPS, type FormulaGroup } from './provaModel.ts';
	import { READY_FORMULAS, type Answers, type Built, type Question, type ReadyFormula, type Source } from './readyFormulas.ts';

	let {
		isOpen,
		sourcesOf,
		onuse,
		onclose
	}: {
		isOpen: boolean;
		sourcesOf: (group: FormulaGroup) => Source[];
		onuse: (ready: ReadyFormula, built: Built) => void;
		onclose: () => void;
	} = $props();

	const id = $props.id();
	let chosen = $state.raw<ReadyFormula>(READY_FORMULAS[0]);
	let answers = $state<Answers>({});
	let isMissing = $state(false);

	const sources = $derived(isOpen ? sourcesOf(chosen.group) : []);
	const built = $derived(chosen.build(answers, sources));

	const candidates = (question: Question): Source[] =>
		sources.filter((source) => {
			if (question.kind === 'conditions') return source.options.length > 0;
			if (question.kind === 'name') return (!question.numbersOnly || source.isNumber) && (!question.compared || source.canCompare);
			return source.isNumber;
		});

	function choose(ready: ReadyFormula) {
		chosen = ready;
		isMissing = false;
		answers = Object.fromEntries(
			ready.questions.map((question) => {
				if (question.kind === 'choice') return [question.key, question.choices[0][0]];
				if (question.kind === 'names') return [question.key, []];
				if (question.kind === 'weights' || question.kind === 'conditions') return [question.key, {}];
				return [question.key, ''];
			})
		);
	}
	// Each opening starts again.
	$effect.pre(() => {
		if (isOpen) choose(READY_FORMULAS[0]);
	});

	const textOf = (key: string) => (typeof answers[key] === 'string' ? answers[key] : '');
	const rowOf = (key: string, name: string) => (typeof answers[key] === 'object' && !Array.isArray(answers[key]) ? (answers[key][name] ?? '') : '');
	const isTicked = (key: string, name: string) => Array.isArray(answers[key]) && answers[key].includes(name);
	function setRow(key: string, name: string, value: string) {
		answers[key] = { ...(answers[key] as Record<string, string>), [name]: value };
	}
	/** In the order of the list, whatever the order they were ticked in. */
	function tickName(question: Question, name: string, isOn: boolean) {
		answers[question.key] = candidates(question)
			.map((source) => source.name)
			.filter((one) => (one === name ? isOn : isTicked(question.key, one)));
	}

	function use(event: SubmitEvent) {
		event.preventDefault();
		isMissing = built === null;
		if (built === null) return;
		onclose();
		onuse(chosen, built);
	}
</script>

{#snippet called(source: Source)}<strong>{source.name}</strong> <span class="muted">{source.help}</span>{/snippet}

<Dialog {isOpen} wide title="Fórmulas prontas" {onclose}>
	<form onsubmit={use}>
		<fieldset class="ready">
			<legend>Qual conta?</legend>
			{#each READY_FORMULAS as ready (ready.id)}
				<label><input type="radio" name="{id}-ready" checked={ready === chosen} onchange={() => choose(ready)} /> {ready.title}</label>
			{/each}
		</fieldset>
		<!-- One height for all of them: choosing another one moves no button. -->
		<div class="questions">
			<p>{chosen.help}</p>
			{#each chosen.questions as question (chosen.id + question.key)}
				{@const field = `${id}-${question.key}`}
				{#if question.kind === 'name'}
					<label for={field}>{question.label}</label>
					<select id={field} value={textOf(question.key)} onchange={(event) => (answers[question.key] = event.currentTarget.value)}>
						<option value="">Escolha</option>
						{#each candidates(question) as source (source.name)}<option value={source.name}>{source.name} · {source.help}</option>{/each}
					</select>
				{:else if question.kind === 'choice'}
					<label for={field}>{question.label}</label>
					<select id={field} value={textOf(question.key)} onchange={(event) => (answers[question.key] = event.currentTarget.value)}>
						{#each question.choices as [value, label] (value)}<option {value}>{label}</option>{/each}
					</select>
				{:else if question.kind === 'number' || question.kind === 'numbers'}
					<label for={field}>{question.label}</label>
					<input id={field} type="text" inputmode={question.kind === 'number' ? 'decimal' : 'text'} autocomplete="off" value={textOf(question.key)} oninput={(event) => (answers[question.key] = event.currentTarget.value)} />
				{:else}
					<fieldset>
						<legend>{question.label}</legend>
						{#each candidates(question) as source (source.name)}
							{#if question.kind === 'names'}
								<label class="row"><input type="checkbox" checked={isTicked(question.key, source.name)} onchange={(event) => tickName(question, source.name, event.currentTarget.checked)} /><span>{@render called(source)}</span></label>
							{:else}
								<label class="row">
									{#if question.kind === 'weights'}
										<input class="short" type="text" inputmode="decimal" autocomplete="off" value={rowOf(question.key, source.name)} oninput={(event) => setRow(question.key, source.name, event.currentTarget.value)} />
									{:else}
										<select class="short" value={rowOf(question.key, source.name)} onchange={(event) => setRow(question.key, source.name, event.currentTarget.value)}>
											<option value="">–</option>
											{#each source.options as option, index (index)}<option value={option}>{option}</option>{/each}
										</select>
									{/if}
									<span>{@render called(source)}</span>
								</label>
							{/if}
						{:else}
							<p class="muted">Esta prova ainda não tem {question.kind === 'conditions' ? 'campos de escolha' : 'números'} que esta fórmula possa usar.</p>
						{/each}
					</fieldset>
				{/if}
			{/each}
		</div>
		<div class="result" aria-live="polite">
			{#if built === null}
				<p class:missing={isMissing}>Responda as perguntas para ver a fórmula.</p>
			{:else}
				<code>{built.formula}</code>
				<p class="muted">Vai para "{GROUPS[chosen.group]}".{built.compare === null ? '' : ` Também põe ${built.compare} em "${GROUPS.min_max}".`} Depois você pode mudar o nome e a fórmula.</p>
			{/if}
		</div>
		<div class="buttons">
			<button type="submit" class="button primary">Usar esta fórmula</button>
			<button type="button" class="button" onclick={onclose}>Cancelar</button>
		</div>
	</form>
</Dialog>

<style>
	form {
		display: grid;
		gap: var(--space-4);
	}
	fieldset {
		min-width: 0;
		margin: 0;
		padding: 0;
		border: 0;
	}
	legend,
	.questions > label {
		display: block;
		margin: var(--space-3) 0 var(--space-1);
		padding: 0;
		font: 600 16px/24px var(--font-data);
	}
	.ready legend {
		margin-top: 0;
	}
	.ready label,
	.row {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 40px;
		font: 500 16px/20px var(--font-data);
	}
	input[type='radio'],
	input[type='checkbox'] {
		flex: none;
		width: 20px;
		height: 20px;
		accent-color: var(--action);
	}
	input[type='text'],
	select {
		width: 100%;
		min-width: 0;
		height: 40px;
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	.row .short {
		flex: 0 0 112px;
		width: 112px;
	}
	.row {
		overflow-wrap: anywhere;
	}
	.questions {
		height: 340px;
		padding: 0 var(--space-3) var(--space-3);
		overflow-y: auto;
		scrollbar-gutter: stable;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	.questions > p:first-child {
		margin-top: var(--space-3);
	}
	.muted {
		color: var(--ink-muted);
		font-weight: 400;
	}
	.result {
		height: 132px;
		overflow-y: auto;
	}
	code {
		display: block;
		padding: var(--space-2) var(--space-3);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		font: 14px/20px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
		overflow-wrap: anywhere;
	}
	.missing {
		color: var(--danger);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
	}
	@media (min-width: 720px) {
		form {
			grid-template-columns: 280px minmax(0, 1fr);
		}
		.result,
		.buttons {
			grid-column: 1 / -1;
		}
	}
	@media (pointer: coarse) {
		.ready label,
		.row {
			min-height: 44px;
		}
	}
</style>
