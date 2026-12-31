<!-- "Colunas prontas": choose one, answer, and see what it writes before it goes to the resultado. -->
<script lang="ts">
	import Dialog from '#lib/screens/notas/Dialog.svelte';
	import { attemptsIn, buildReady, READY_COLUMNS, suggestedHeader, valuesIn, type ReadyAnswers, type ReadyColumn } from './readyColumns.ts';
	import type { ColumnItem, ResultadoPreview } from './resultadoModel.ts';

	let { isOpen, items, names, onuse, onclose }: { isOpen: boolean; items: ColumnItem[]; names: ResultadoPreview['names']; onuse: (id: ReadyColumn, columns: string[]) => void; onclose: () => void } = $props();

	const id = $props.id();
	let chosen = $state<ReadyColumn>('identity');
	let answers = $state<ReadyAnswers>({ header: '', name: '', names: [], best: 'lower' });
	let isMissing = $state(false);

	function choose(ready: ReadyColumn) {
		chosen = ready;
		isMissing = false;
		answers = { header: suggestedHeader(ready, items), name: '', names: [], best: 'lower' };
	}
	// Each opening starts again.
	$effect.pre(() => {
		if (isOpen) choose('identity');
	});
	const attempts = $derived(attemptsIn(names));
	const values = $derived(valuesIn(names));
	const built = $derived(buildReady(chosen, answers, items, names));

	function use(event: SubmitEvent) {
		event.preventDefault();
		isMissing = built === null;
		if (built === null) return;
		onclose();
		onuse(chosen, built);
	}
</script>

<Dialog {isOpen} wide title="Colunas prontas" {onclose}>
	<form onsubmit={use}>
		<fieldset class="ready">
			<legend>Qual coluna?</legend>
			{#each READY_COLUMNS as ready (ready.id)}
				<label class="row"><input type="radio" name="{id}-ready" checked={ready.id === chosen} onchange={() => choose(ready.id)} /> {ready.title}</label>
			{/each}
		</fieldset>
		<!-- One height for all of them: choosing another one moves no button. -->
		<div class="questions">
			<p>{READY_COLUMNS.find((ready) => ready.id === chosen)?.help}</p>
			{#if chosen !== 'identity'}
				<label for="{id}-header">Título</label>
				<input id="{id}-header" type="text" autocomplete="off" bind:value={answers.header} />
			{/if}
			{#if chosen === 'attempts'}
				<label for="{id}-attempts">Tentativas</label>
				<select id="{id}-attempts" bind:value={answers.name}>
					<option value="">{attempts.length === 0 ? 'Nenhuma prova marcada tem tentativas numeradas' : 'Escolha'}</option>
					{#each attempts as { start, times, help } (start)}<option value={start}>${start}1 a ${start}{times} · {help}</option>{/each}
				</select>
				<label for="{id}-best">A melhor é</label>
				<select id="{id}-best" bind:value={answers.best}><option value="lower">a menor (tempo)</option><option value="higher">a maior (distância, nota)</option></select>
			{:else if chosen === 'points'}
				<label for="{id}-value">Valor</label>
				<select id="{id}-value" bind:value={answers.name}>
					<option value="">Escolha</option>
					{#each values as { name, help, provas } (name)}<option value={name}>{name} · {help || provas.at(-1)}</option>{/each}
				</select>
			{:else if chosen === 'sum'}
				<fieldset>
					<legend>Valores</legend>
					{#each values as { name, help, provas } (name)}
						<label class="row"><input type="checkbox" value={name} bind:group={answers.names} /><span><strong>{name}</strong> <span class="muted">{provas.at(-1)}{help === '' ? '' : ` · ${help}`}</span></span></label>
					{/each}
				</fieldset>
			{/if}
		</div>
		<div class="result" aria-live="polite">
			{#if built === null}
				<p class:missing={isMissing}>{chosen === 'identity' ? 'Este resultado já tem as três.' : 'Responda as perguntas para ver a coluna.'}</p>
			{:else}
				{#each built as column (column)}<code>{column}</code>{/each}
			{/if}
		</div>
		<div class="buttons">
			<button type="submit" class="button primary">Usar</button>
			<button type="button" class="button" onclick={onclose}>Cancelar</button>
		</div>
	</form>
</Dialog>

<style>
	/* Not under the buttons, when the keyboard goes to it. */
	input,
	select {
		scroll-margin-bottom: 96px;
	}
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
	.row {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 44px;
		font: 500 16px/20px var(--font-data);
		overflow-wrap: anywhere;
	}
	.row input {
		flex: none;
		width: 20px;
		height: 20px;
		accent-color: var(--action);
	}
	input[type='text'],
	select {
		width: 100%;
		height: 40px;
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	.questions {
		height: 320px;
		padding: var(--space-3);
		overflow-y: auto;
		scrollbar-gutter: stable;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	.muted {
		color: var(--ink-muted);
		font-weight: 400;
	}
	.result {
		height: 116px;
		overflow-y: auto;
	}
	code {
		display: block;
		margin-bottom: 2px;
		padding: var(--space-1) var(--space-3);
		background: var(--surface-sunken);
		font: 14px/20px ui-monospace, 'Cascadia Mono', Consolas, 'Liberation Mono', monospace;
		overflow-wrap: anywhere;
	}
	.missing {
		color: var(--danger);
	}
	/* Always in sight, over the end of the window, however little room there is. */
	.buttons {
		position: sticky;
		bottom: 0;
		margin: 0 calc(-1 * var(--space-4)) calc(-1 * var(--space-6));
		padding: var(--space-3) var(--space-4);
		border-top: 1px solid var(--line);
		background: var(--surface-raised);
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
</style>
