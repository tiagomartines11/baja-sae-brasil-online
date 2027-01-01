<!--
	The head of a selection: when it ran, whether it still counts, the places
	and the approval. Every line has its room, with or without a text, because
	a decision further down changes what is written here.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { allocationAddress } from '../allocation.ts';
	import { roundAddress } from '../rounds.ts';
	import { approvalLine, defaultDayLine, fitsLine, gapLine, gapsLine, hasWhoFits, ranLine, whoFits, whyNotApprove, type SelectionPage, type SelectionRun } from '../selection.ts';

	let {
		program,
		mayPrepare,
		page,
		run,
		onrun,
		onapprove,
		onwaitlist
	}: {
		program: string;
		/** False: only to read. */
		mayPrepare: boolean;
		page: SelectionPage;
		run: SelectionRun;
		onrun: () => void;
		onapprove: () => void;
		/** Shows the waitlist, in the list below. */
		onwaitlist: () => void;
	} = $props();
	let reading = $state<'gaps' | 'changes' | null>(null);
	const whyNot = $derived(whyNotApprove(run, page.may_decide));
	const approvers = $derived(run.approvals.filter(({ counts }) => counts).map(({ by, at }) => `${by ?? 'Alguém do RH'}, em ${momentLabel(at)}`));
</script>

<section aria-label="Situação da seleção">
	<div class="ran">
		<p>{ranLine(run)}</p>
		<!-- Beside the sentence and not in it: the sentence changes when somebody else runs the selection, and the link stays where it is. -->
		<a href={allocationAddress(program, page.id, 'panorama')}>Ver em números</a>
		{#if mayPrepare && page.published_at === null}<button type="button" class="button" onclick={onrun}>Rodar de novo</button>{/if}
	</div>
	<p class="changes" class:warn={run.out_of_date.length > 0} role="status">
		{#if page.published_at !== null}
			O resultado foi publicado em {momentLabel(page.published_at)}. Ele não muda mais aqui.
		{:else if run.out_of_date.length > 0}
			Isto mudou depois: {run.out_of_date[0]}
			{#if run.out_of_date.length > 1}<button type="button" class="as-link" onclick={() => (reading = 'changes')}>Ver tudo o que mudou</button>{/if}
		{:else}
			Nada mudou desde então.
		{/if}
	</p>
	<dl>
		<div>
			<dt>Pessoas com lugar</dt>
			<dd>{run.counts.selecionado} de {run.limit}</dd>
		</div>
		<div>
			<dt>Vagas da demanda</dt>
			<dd>{gapsLine(run.gaps)} {#if run.gaps.length > 0}<button type="button" class="as-link" onclick={() => (reading = 'gaps')}>Ver onde</button>{/if}</dd>
		</div>
		<div>
			<dt>Reserva para novatos</dt>
			<dd>{run.newcomers.places === 0 ? 'Nenhuma' : `${run.newcomers.taken} de ${run.newcomers.places}`}</dd>
		</div>
		<div>
			<dt>Aprovação</dt>
			<dd>{approvalLine(run)}</dd>
		</div>
	</dl>
	{#if page.published_at === null}
		<p class="fits" class:warn={hasWhoFits(run.gaps)}>
			{fitsLine(run.gaps)}
			{#if hasWhoFits(run.gaps)}<button type="button" class="as-link" onclick={() => (reading = 'gaps')}>Ver quem cabe</button>{/if}
		</p>
	{/if}
	{#if run.default_days.length > 0}
		<h3>Na atividade padrão do dia</h3>
		<ul class="defaults">{#each run.default_days as day (day.day)}<li>{defaultDayLine(day)}</li>{/each}</ul>
	{/if}
	{#if mayPrepare || run.state === 'aprovada'}<div class="approve">
		{#if run.state === 'aprovada'}
			<p>Aprovada por {approvers.join('; ') || 'alguém do RH'}. Ninguém fica sabendo antes da <a href={roundAddress(program, page.id, 'publicar')}>publicação</a>.</p>
		{:else}
			<button type="button" class="button primary" disabled={whyNot !== null} aria-describedby="why-not" onclick={onapprove}>Aprovar a seleção</button>
			<p id="why-not">{whyNot ?? 'Confira a lista antes. Aprovar ainda não avisa ninguém.'}</p>
		{/if}
	</div>{/if}
</section>

{#if reading !== null}
	<ConfirmDialog title={reading === 'gaps' ? 'Vagas sem ninguém' : 'O que mudou depois que rodou'} cancelLabel="Fechar" onclose={() => (reading = null)}>
		<ul>
			{#if reading === 'gaps'}
				{#each run.gaps as gap (gap.line)}
					<li>{gapLine(gap)}{#if page.published_at === null}<span class="who">{whoFits(gap)}</span>{/if}</li>
				{/each}
			{:else}
				{#each run.out_of_date as change (change)}<li>{change}</li>{/each}
			{/if}
		</ul>
		{#if reading === 'gaps' && page.published_at === null && hasWhoFits(run.gaps)}
			<p>Essas pessoas ficaram fora pelo limite de {run.limit} ou pelo mínimo de dias das regras.{#if mayPrepare}&nbsp;Você pode selecionar alguém na lista, ou <a href={roundAddress(program, page.id, 'ajustes')}>mudar o limite</a> e rodar de novo.{/if}</p>
			<button
				type="button"
				class="button"
				onclick={() => {
					reading = null;
					onwaitlist();
				}}>Ver a lista de espera</button
			>
		{/if}
	</ConfirmDialog>
{/if}

<style>
	.ran,
	.approve {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-4);
	}
	.ran p,
	.approve p {
		flex: 1 1 280px;
	}
	.ran .button,
	.approve .button {
		min-height: var(--size-touch);
	}
	.ran a {
		display: inline-flex;
		align-items: center;
		min-height: var(--size-touch);
		color: var(--link);
	}
	.changes {
		min-height: 72px;
		padding: var(--space-3) 0;
		color: var(--ink-muted);
		line-height: 24px;
	}
	/* As easy to press as any button, and the line it is in stays as tall as the others. */
	.as-link {
		margin-block: -10px;
	}
	.fits {
		min-height: 72px;
		color: var(--ink-muted);
		line-height: 24px;
	}
	h3 {
		color: var(--ink-muted);
		font: 400 15px/24px var(--font-body);
	}
	.defaults {
		margin-bottom: var(--space-4);
		padding: 0;
		list-style: none;
		font: 600 16px/24px var(--font-data);
	}
	.who {
		display: block;
		color: var(--ink-muted);
	}
	.fits.warn,
	.changes.warn {
		color: var(--warn);
		font-weight: 600;
	}
	dl {
		display: grid;
		grid-template-columns: repeat(2, 1fr);
		gap: var(--space-3) var(--space-4);
		margin: 0 0 var(--space-4);
	}
	dt {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	dd {
		min-height: 48px;
		margin: 0;
		font: 600 16px/24px var(--font-data);
	}
	.approve p {
		min-height: 48px;
		color: var(--ink-muted);
	}
	a {
		color: var(--link);
	}
	ul {
		margin: 0;
		padding-left: var(--space-6);
	}
	@media (max-width: 599px) {
		dd {
			min-height: 72px;
		}
		.approve p {
			flex-basis: 100%;
		}
		/* The button goes away once it is approved. */
		.approve {
			align-content: start;
			min-height: 104px;
		}
	}
	@media (min-width: 600px) {
		.changes,
		.fits {
			min-height: 48px;
		}
	}
	@media (min-width: 1000px) {
		dl {
			grid-template-columns: repeat(4, 1fr);
		}
	}
</style>
