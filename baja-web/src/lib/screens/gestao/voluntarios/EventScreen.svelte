<!-- How the sign-up of one event is going: the dates, how many people, and whether the e-mails are leaving. -->
<script lang="ts">
	import { Sorting, sortRows } from '#lib/components/sorting.svelte.ts';
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import EmailServiceNotice from './components/EmailServiceNotice.svelte';
	import EventAudience from './components/EventAudience.svelte';
	import ExceptionList from './components/ExceptionList.svelte';
	import SortHeader from './components/SortHeader.svelte';
	import { setupAddress } from './setup.ts';
	import { API, EMAIL, eventState, type EventExceptions, type EventProgress, type ManagedEvent, type ManagedProgram } from './words.ts';

	const EMAIL_COLUMNS = [{ code: 'kind', label: 'Assunto' }, { code: 'sent', label: 'Enviados' }, { code: 'waiting', label: 'Na fila' }, { code: 'not_sent', label: 'Não saíram' }];

	let { program, event }: { program: ManagedProgram; event: ManagedEvent } = $props();
	const screen = loadScreen<EventProgress>(() => `${API}/event?prog=${program.id}&event=${event.id}`);
	/** Who was let in, and why: HR's. Who only reads does not ask for it. */
	const letIn = loadScreen<EventExceptions>(() => program.may_prepare ? `${API}/event/exceptions?prog=${program.id}&event=${event.id}` : null);
	const row = (question: string, line: string | number | null) => ({ key: question, question, lines: line === null ? [] : [String(line)] });
	const emailOrder = new Sorting();
	const emailValue = (email: EventProgress['emails'][number], column: string) => (column === 'sent' ? email.sent : column === 'waiting' ? email.waiting : column === 'not_sent' ? email.not_sent : (EMAIL[email.kind] ?? email.kind));
</script>

{#if program.may_prepare}
	<LoadedPage screen={letIn} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(exceptions: EventExceptions)}{@render page(exceptions)}{/snippet}
	</LoadedPage>
{:else}
	{@render page({ exceptions: [] })}
{/if}

{#snippet page({ exceptions }: EventExceptions)}
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
		{#snippet children(data: EventProgress)}
			<p class="state">{eventState(data, new Date())}</p>
			<div class="columns">
				<section>
					<h2>Pessoas</h2>
					<AnswerList
						rows={[
							row('Convidadas', data.invited),
							row('Inscritas', data.signed_up),
							row('Começaram e não enviaram', data.started),
							row('Cancelaram', data.withdrew),
							...(data.audience !== 'todos' || data.out_of_audience > 0 ? [row('Inscritas que estão fora do público', data.out_of_audience)] : []),
							...(data.only_imported > 0 ? [row('Vieram de uma planilha', data.only_imported)] : [])
						]}
					/>
				</section>
				<section>
					<h2>Prazos</h2>
					<AnswerList
						blank="Sem data"
						rows={[row('As inscrições abrem', data.opens_at === null ? null : momentLabel(data.opens_at)), row('As inscrições fecham', data.closes_at === null ? null : momentLabel(data.closes_at))]}
					/>
					<EventAudience {program} event={data} onchanged={program.may_prepare ? () => screen.reload() : undefined} />
					{#if program.may_prepare}<p class="muted"><a href={setupAddress(program.id, event.id)}>Preparar este evento</a>: datas, textos, e-mails, abrir e encerrar. As perguntas ainda mudam só pelo arquivo.</p>{/if}
				</section>
			</div>

			<section>
				<h2>E-mails deste evento</h2>
				<EmailServiceNotice service={data.queue.service} />
				{#if data.emails.length === 0}
					<p class="muted">Nenhum ainda.</p>
				{:else}
					<table>
						<thead><tr>{#each EMAIL_COLUMNS as { code, label } (code)}<SortHeader list={emailOrder} {code} {label} isNumeric={code !== 'kind'} />{/each}</tr></thead>
						<tbody>
							{#each sortRows(data.emails, emailOrder.sort, emailValue) as { kind, sent, waiting, not_sent, unsure } (kind)}
								<tr><th scope="row">{EMAIL[kind] ?? kind}{#if unsure > 0}<span class="muted"> ({unsure} sem confirmação)</span>{/if}</th><td>{sent}</td><td>{waiting}</td><td>{not_sent}</td></tr>
							{/each}
						</tbody>
					</table>
				{/if}
				<p class="muted">Na fila do site todo: {data.queue.waiting}.</p>
			</section>
			{#if program.may_prepare && (data.audience !== 'todos' || exceptions.length > 0)}
				<ExceptionList {program} {event} {exceptions} onchanged={(answer) => (letIn.data = answer)} />
			{/if}
		{/snippet}
	</LoadedPage>
{/snippet}

<style>
	.state {
		margin-bottom: var(--space-6);
		font: 600 18px/28px var(--font-data);
	}
	.columns {
		display: grid;
		gap: var(--space-8);
		margin-bottom: var(--space-8);
	}
	@media (min-width: 900px) {
		.columns {
			grid-template-columns: 1fr 1fr;
		}
	}
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	.muted {
		margin-top: var(--space-2);
		color: var(--ink-muted);
	}
	table {
		width: 100%;
		max-width: 720px;
		border-collapse: collapse;
	}
	th,
	td {
		padding: var(--space-2);
		border-bottom: 1px solid var(--line);
		text-align: right;
	}
	th:first-child {
		padding-left: 0;
		text-align: left;
	}
	tbody th {
		font-weight: 400;
	}
</style>
