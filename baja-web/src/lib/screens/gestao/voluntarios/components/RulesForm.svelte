<!-- Writing the rules, block by block, in the order in which a selection uses them. -->
<script lang="ts">
	import { tick } from 'svelte';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { CERTAINTY_CHOICE, TIE_BREAKER, type RulesEditor, type RulesPage, type TieBreakerBlock } from '../rulesEditor.svelte.ts';
	import FactList from './FactList.svelte';
	import RuleCard from './RuleCard.svelte';

	let { editor, page }: { editor: RulesEditor; page: RulesPage } = $props();

	let form = $state<HTMLElement>();
	/** Where a fact goes when its name is pressed. */
	let lastFormula: HTMLTextAreaElement | null = null;

	function remember(event: FocusEvent) {
		if (event.target instanceof HTMLTextAreaElement && event.target.dataset.formula !== undefined) lastFormula = event.target;
	}
	function insert(code: string) {
		const field = lastFormula?.isConnected ? lastFormula : form?.querySelector<HTMLTextAreaElement>('[data-formula]');
		if (field === null || field === undefined) return;
		field.setRangeText(`$${code}`, field.selectionStart, field.selectionEnd, 'end');
		// As if it had been typed: bind:value hears it.
		field.dispatchEvent(new Event('input', { bubbles: true }));
		field.focus();
	}

	/** The new card is at the end of its list: go there. */
	async function show(key: string) {
		await tick();
		form?.querySelector<HTMLElement>(`[data-place="${key}"] :is(input, textarea)`)?.focus();
	}

	const isUsed = (kind: TieBreakerBlock['kind']) => kind !== 'formula' && editor.tie_breakers.some((block) => block.kind === kind);
	const reportRounds = $derived(page.other_rounds.filter(({ kind }) => kind === 'entrega'));
	const errorOf = (place: string) => editor.errors[place] ?? '';
</script>

{#snippet formula(block: { formula?: string }, label: string)}
	<label class="field">
		<span>{label}</span>
		<textarea class="input code" rows="2" maxlength="500" spellcheck="false" autocapitalize="off" data-formula bind:value={block.formula}></textarea>
	</label>
{/snippet}
{#snippet nameOf(block: { name?: string })}
	<label class="field"><span>Nome, só para o RH</span><input class="input" type="text" maxlength="80" bind:value={block.name} /></label>
{/snippet}

<div class="columns" bind:this={form} onfocusin={remember}>
	<aside aria-label="O que uma fórmula pode usar"><FactList facts={page.facts} oninsert={insert} /></aside>
	<div class="blocks">
		<section>
			<h3>Quem pode participar</h3>
			<p class="muted">Todas estas regras precisam valer para a pessoa.</p>
			<ol data-place="eligibility" tabindex="-1">
				{#each editor.eligibility as block, index (block.key)}
					<RuleCard {editor} list="eligibility" blockKey={block.key} {index} title={block.kind === 'formado_ha' ? 'Tempo de formado' : block.name || 'Fórmula sem nome'}>
						{#if block.kind === 'formado_ha'}
							<label class="field short"><span>Formado há pelo menos (anos)</span><input class="input" type="number" inputmode="numeric" min="1" max="50" bind:value={block.years} /></label>
						{:else}
							{@render nameOf(block)}
							{@render formula(block, 'Fórmula: participa quem')}
						{/if}
						<label class="field"><span>Texto para quem fica de fora</span><textarea class="input" rows="2" maxlength="500" bind:value={block.public_text}></textarea></label>
						<div class="reads">
							{#if block.public_text?.trim()}
								<span class="muted">Quem fica de fora vai ler assim:</span>
								<!-- The same words and look as on the person's own page (PartList.svelte). -->
								<div class="page" data-testid="as-read"><strong>{page.name}</strong><span>Não elegível</span><p>{block.public_text.trim()}</p></div>
							{:else}
								<span class="muted">Sem um texto, esta regra não deixa ninguém de fora: a pessoa vai para “Precisa de decisão”.</span>
							{/if}
						</div>
					</RuleCard>
				{/each}
			</ol>
			<p class="error" role="status">{errorOf('eligibility')}</p>
			<div class="add">
				<button type="button" class="button" onclick={() => show(editor.add('eligibility', 'formado_ha'))}>+ Tempo de formado</button>
				<button type="button" class="button" onclick={() => show(editor.add('eligibility', 'formula'))}>+ Regra com fórmula</button>
			</div>
		</section>

		<section>
			<h3>Lugares para novatos</h3>
			<label class="field short" data-place="newcomers_percent" tabindex="-1">
				<span>Parte do limite de pessoas (%)</span>
				<input class="input" type="number" inputmode="numeric" min="0" max="100" bind:value={editor.newcomers_percent} />
			</label>
			<p class="muted">Arredondada para cima. Os lugares que nenhum novato ocupar vão para as outras pessoas.</p>
			<p class="error" role="status">{errorOf('newcomers_percent')}</p>
		</section>

		<section>
			<h3>Prioridades</h3>
			<p class="muted">Em ordem: cada pessoa entra na primeira que servir para ela.</p>
			<ol data-place="priorities" tabindex="-1">
				{#each editor.priorities as block, index (block.key)}
					<RuleCard {editor} list="priorities" blockKey={block.key} {index} title={block.name || 'Prioridade sem nome'}>
						{@render nameOf(block)}
						{@render formula(block, 'Fórmula: entra aqui quem')}
					</RuleCard>
				{/each}
			</ol>
			<p class="error" role="status">{errorOf('priorities')}</p>
			<div class="add"><button type="button" class="button" onclick={() => show(editor.add('priorities'))}>+ Prioridade</button></div>
		</section>

		<section>
			<h3>Desempates</h3>
			<p class="muted">Em ordem, entre pessoas da mesma prioridade. Depois do último, sorteio.</p>
			<ol data-place="tie_breakers" tabindex="-1">
				{#each editor.tie_breakers as block, index (block.key)}
					<RuleCard {editor} list="tie_breakers" blockKey={block.key} {index} title={block.kind === 'formula' ? block.name || 'Fórmula sem nome' : TIE_BREAKER[block.kind].name}>
						<p class="muted">{TIE_BREAKER[block.kind].text}</p>
						{#if block.kind === 'pedido_do_chefe'}
							<label class="field short"><span>Quantos pedidos podem valer</span><input class="input" type="number" inputmode="numeric" min="1" max="500" bind:value={block.limit} /></label>
						{:else if block.kind === 'formula'}
							{@render nameOf(block)}
							{@render formula(block, 'Fórmula: o número')}
						{/if}
					</RuleCard>
				{/each}
			</ol>
			<p class="error" role="status">{errorOf('tie_breakers')}</p>
			<div class="add">
				{#each Object.entries(TIE_BREAKER) as [kind, { name }] (kind)}
					<button type="button" class="button" disabled={isUsed(kind as TieBreakerBlock['kind'])} onclick={() => show(editor.add('tie_breakers', kind as TieBreakerBlock['kind']))}>+ {name}</button>
				{/each}
			</div>
		</section>

		<section>
			<h3>Ajustes das regras</h3>
			<label class="field" data-place="settings.previous_round" tabindex="-1">
				<span>Rodada anterior, para saber quem ficou de fora</span>
				<select class="input" bind:value={editor.settings.previous_round}>
					<option value={null}>Nenhuma</option>
					{#each page.other_rounds as { code, name } (code)}<option value={code}>{name}</option>{/each}
				</select>
			</label>
			<p class="error" role="status">{errorOf('settings.previous_round')}</p>

			<fieldset data-place="settings.report_rounds" tabindex="-1">
				<legend>Rodadas de relatórios que contam</legend>
				<label class="choice"><input type="radio" name="reports" checked={editor.settings.report_rounds === null} onchange={() => (editor.settings.report_rounds = null)} /> As deste evento que já terminaram</label>
				<label class="choice"><input type="radio" name="reports" checked={editor.settings.report_rounds !== null} onchange={() => (editor.settings.report_rounds = [])} /> Só as que eu escolher</label>
				{#if editor.settings.report_rounds !== null}
					{#each reportRounds as { code, name } (code)}
						<label class="choice inner"><input type="checkbox" value={code} bind:group={editor.settings.report_rounds} /> {name}</label>
					{:else}
						<p class="muted inner">Não há rodadas de relatórios.</p>
					{/each}
				{/if}
			</fieldset>
			<p class="error" role="status">{errorOf('settings.report_rounds')}</p>

			{#if page.kind === 'presenca'}
				<fieldset data-place="settings.scarce_days" tabindex="-1">
					<legend>Dias difíceis de preencher</legend>
					{#each page.days as day (day)}<label class="choice"><input type="checkbox" value={day} bind:group={editor.settings.scarce_days} /> {dayLabel(day)}</label>{/each}
				</fieldset>
				<p class="error" role="status">{errorOf('settings.scarce_days')}</p>
				<label class="field short" data-place="settings.least_days" tabindex="-1">
					<span>Mínimo de dias que a pessoa precisa cobrir</span>
					<input class="input" type="number" inputmode="numeric" min="1" max={page.days.length} bind:value={editor.settings.least_days} />
				</label>
				<p class="error" role="status">{errorOf('settings.least_days')}</p>
			{/if}

			<fieldset data-place="settings.certainty" tabindex="-1">
				<legend>O que conta como experiência</legend>
				{#each Object.entries(CERTAINTY_CHOICE) as [value, label] (value)}<label class="choice"><input type="checkbox" {value} bind:group={editor.settings.certainty} /> {label}</label>{/each}
			</fieldset>
			<p class="error" role="status">{errorOf('settings.certainty')}</p>
		</section>
	</div>
</div>

<style>
	@media (min-width: 1000px) {
		.columns {
			display: grid;
			grid-template-columns: minmax(0, 1fr) 320px;
			align-items: start;
			gap: var(--space-6);
		}
		aside {
			position: sticky;
			top: var(--space-4);
			order: 2;
		}
	}
	aside {
		margin-bottom: var(--space-6);
	}
	section {
		margin-bottom: var(--space-8);
	}
	h3 {
		margin: 0;
		font: 600 20px/28px var(--font-data);
	}
	ol {
		display: grid;
		gap: var(--space-3);
		margin: var(--space-3) 0 0;
		padding: 0;
		list-style: none;
	}
	.muted {
		color: var(--ink-muted);
	}
	.field {
		display: grid;
		gap: var(--space-1);
		margin-top: var(--space-3);
	}
	.short {
		max-width: 320px;
	}
	.code {
		font-family: ui-monospace, Menlo, Consolas, monospace;
	}
	.reads {
		margin-top: var(--space-3);
	}
	.page {
		margin-top: var(--space-1);
		padding: var(--space-3) var(--space-4);
		border-left: 3px solid var(--line-strong);
		background: var(--bg);
		overflow-wrap: anywhere;
	}
	.page strong,
	.page span {
		display: block;
		font: 600 16px/24px var(--font-data);
	}
	.page p {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.error {
		min-height: 28px;
		padding: var(--space-1) 0;
		color: var(--danger);
		font: 600 15px/20px var(--font-data);
	}
	.add {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
	}
	fieldset {
		display: grid;
		gap: var(--space-1);
		max-width: 560px;
		margin: var(--space-3) 0 0;
		padding: 0;
		border: 0;
	}
	legend {
		padding: 0 0 var(--space-1);
	}
	.inner {
		margin-left: var(--space-8);
	}
</style>
