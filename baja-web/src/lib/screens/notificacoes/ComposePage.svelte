<!--
	Writing a notification: for who follows the event, or some of its teams.
	Before sending, the page shows the text as it will be and how many devices
	it reaches. For who may send the event's notifications.
-->
<script lang="ts">
	import { untrack } from 'svelte';
	import type { NotificationCompose, NotificationPreview } from '#lib/api/appClient.ts';
	import { ApiError, fetchEvent } from '#lib/api/client.ts';
	import type { ResultadoSummary } from '#lib/api/types.ts';
	import Notice from '#lib/components/Notice.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { OTHER_PERSON, session } from '#lib/session/session.svelte.ts';
	import { eventPageAddress, eventResultsAddress } from '#lib/site/navigation.ts';
	import { findTeams } from './teams.ts';
	import { audienceText, devicesText } from './texts.ts';

	let { evt }: { evt: string } = $props();

	let answer = $state.raw<NotificationCompose | null>(null);
	/** Only for the menu of results; without them the other links still work. */
	let resultados = $state.raw<ResultadoSummary[]>([]);
	let error = $state.raw<ApiError | null>(null);
	let attempt = $state(0);

	$effect(() => {
		void attempt;
		const cancel = new AbortController();
		error = null;
		Promise.all([
			session.get<NotificationCompose>(`/notifications/compose?evt=${evt}`, cancel.signal),
			fetchEvent(evt, cancel.signal).then((event) => event.resultados).catch(() => [])
		])
			.then(([loaded, results]) => {
				resultados = results;
				answer = loaded;
			})
			.catch((cause) => {
				if (!cancel.signal.aborted) error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir a página.', 0, null);
			});
		return () => cancel.abort();
	});
	const ownerIsBack = $derived(error?.code === OTHER_PERSON && session.problem === null);
	$effect(() => {
		if (ownerIsBack) untrack(() => attempt++);
	});

	// ---- What is typed ---------------------------------------------------------

	let title = $state('');
	let text = $state('');
	let opens = $state<'event' | 'result' | 'other'>('event');
	let result = $state('');
	let otherLink = $state('');
	let audience = $state<'event' | 'teams'>('event');
	let chosen = $state<number[]>([]);
	let typed = $state('');

	const link = $derived(opens === 'event' ? eventPageAddress(evt) : opens === 'result' ? `${eventResultsAddress(evt)}&r=${result}` : otherLink.trim());
	const teams = $derived(audience === 'event' ? null : [...chosen].sort((a, b) => a - b));

	// ---- Reviewing and sending -------------------------------------------------

	let wrong = $state.raw<Record<string, string>>({});
	let problem = $state('');
	let isSending = $state(false);
	/**
	 * What was reviewed: exactly this is sent. `request` is new for each
	 * review; when an answer is lost, sending again with the same one does
	 * not send twice.
	 */
	let reviewed = $state.raw<{ body: Record<string, unknown>; preview: NotificationPreview; request: string } | null>(null);
	let sent = $state(false);

	async function send<Answer>(path: string, body: Record<string, unknown>, then: (answer: Answer) => void) {
		if (isSending) return;
		isSending = true;
		wrong = {};
		problem = '';
		try {
			then(await session.send<Answer>('POST', `/notifications/${path}?evt=${evt}`, body));
		} catch (cause) {
			wrong = cause instanceof ApiError ? cause.fields : {};
			problem = cause instanceof ApiError ? cause.message : 'Nada foi enviado. Tente de novo.';
		} finally {
			isSending = false;
		}
	}

	function review(event: SubmitEvent) {
		event.preventDefault();
		if (opens === 'result' && result === '') {
			wrong = { link: 'Escolha um resultado.' };
			return;
		}
		const body = { title, text, link, teams };
		void send<NotificationPreview>('preview', body, (preview) => {
			reviewed = { body, preview, request: crypto.randomUUID() };
			scrollTo(0, 0);
		});
	}

	function confirm() {
		if (reviewed === null) return;
		void send('send', { ...reviewed.body, request: reviewed.request }, () => (sent = true));
	}

	function another() {
		title = text = '';
		reviewed = null;
		sent = false;
	}

	const sentAddress = $derived(`/notificacoes/enviadas?evt=${evt}`);
</script>

{#snippet mistake(field: string)}<p class="wrong" id="{field}-wrong">{wrong[field] ?? ''}</p>{/snippet}

{#snippet captureNotice()}
	<Notice kind="warn" title="Modo captura: nada sai daqui">As mensagens ficam em “Notificações enviadas” e só chegam de verdade aos aparelhos de teste.</Notice>
{/snippet}

{#if error !== null && answer === null}
	<h1>Enviar notificação</h1>
	{#if error.httpStatus === 403 && error.code !== OTHER_PERSON}
		<Notice kind="warn" title="Você não envia notificações deste evento">Se deveria, fale com quem organiza o evento. <a href="/">Ver os meus eventos</a></Notice>
	{:else}
		<Notice kind="danger" title="Não foi possível abrir a página">{error.message}</Notice>
		<button type="button" class="button retry" onclick={() => attempt++}>Tentar de novo</button>
	{/if}
{:else if answer === null}
	<h1>Enviar notificação</h1>
	<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 420px"></span></div>
{:else if reviewed !== null}
	{@const { preview } = reviewed}
	<h1>{sent ? 'Notificação pedida' : 'Confira antes de enviar'}</h1>
	{#if preview.capture}{@render captureNotice()}{/if}
	<div class="phone">
		<strong>{preview.title}</strong>
		<p>{preview.text}</p>
		<small>{preview.link}</small>
	</div>
	<p class="reach">{preview.capture ? 'Fora do modo captura, iria para' : sent ? 'Está saindo para' : 'Vai para'} <strong>{devicesText(preview.devices)}</strong></p>
	<p class="help">{audienceText(reviewed.body.teams as number[] | null)}, em {preview.event.title}.</p>
	<p class="wrong" role="status">{problem}</p>
	<div class="buttons">
		{#if sent}
			<a class="button" href={sentAddress}>Ver o que aconteceu com ela</a>
			<button type="button" class="button" onclick={another}>Escrever outra</button>
		{:else}
			<button type="button" class="button primary" aria-disabled={isSending} onclick={confirm}>Enviar</button>
			<button type="button" class="button" aria-disabled={isSending} onclick={() => !isSending && (reviewed = null)}>Voltar</button>
		{/if}
	</div>
{:else}
	<h1>Enviar notificação</h1>
	<p class="event">{answer.event.title} <TestMark event={answer.event} /></p>
	{#if answer.event.test}<p class="help">Nada é enviado de um evento de teste.</p>{/if}
	{#if answer.capture}{@render captureNotice()}{/if}
	<form onsubmit={review}>
		<label class="field" for="title">Título</label>
		<input id="title" type="text" bind:value={title} maxlength="60" autocomplete="off" aria-describedby="title-wrong" />
		{@render mistake('title')}

		<label class="field" for="text">Mensagem</label>
		<textarea id="text" bind:value={text} rows="4" maxlength="240" aria-describedby="text-wrong"></textarea>
		{@render mistake('text')}

		<fieldset>
			<legend>Ao tocar, abre</legend>
			<label class="choice"><input type="radio" value="event" bind:group={opens} /> A página do evento</label>
			<label class="choice"><input type="radio" value="result" bind:group={opens} disabled={resultados.length === 0} /> Um resultado</label>
			<!-- Always there, so that choosing moves nothing. -->
			<select class="under" aria-label="Qual resultado" bind:value={result} disabled={opens !== 'result'}>
				<option value="">Escolha o resultado</option>
				{#each resultados as { id, name, group } (id)}<option value={id}>{group === null ? name : `${group}: ${name}`}</option>{/each}
			</select>
			<label class="choice"><input type="radio" value="other" bind:group={opens} /> Outra página dos nossos sites</label>
			<input class="under" type="text" aria-label="Endereço da página" placeholder="/relogio" bind:value={otherLink} disabled={opens !== 'other'} autocomplete="off" aria-describedby="link-wrong" />
			{@render mistake('link')}
		</fieldset>

		<fieldset>
			<legend>Para</legend>
			<label class="choice"><input type="radio" value="event" bind:group={audience} /> Quem segue o evento</label>
			<label class="choice"><input type="radio" value="teams" bind:group={audience} disabled={answer.teams.length === 0} /> Quem segue uma ou mais equipes</label>
			<fieldset class="teams" disabled={audience !== 'teams'} aria-label="Equipes">
				<p class="help">{chosen.length === 0 ? 'Nenhuma equipe escolhida.' : `Escolhidas: ${[...chosen].sort((a, b) => a - b).join(', ')}.`}</p>
				<input type="search" aria-label="Buscar equipe" placeholder="Buscar número, equipe ou escola" bind:value={typed} autocomplete="off" />
				<div class="list">
					{#each findTeams(answer.teams, typed) as team (team.number)}
						<label class="choice"><input type="checkbox" value={team.number} bind:group={chosen} /> {team.number} · {team.name}</label>
					{/each}
				</div>
			</fieldset>
			{@render mistake('teams')}
		</fieldset>

		<p class="wrong" role="status">{problem}</p>
		<div class="buttons">
			<button type="submit" class="button primary" aria-disabled={isSending}>Revisar</button>
			<a class="button" href={sentAddress}>Notificações enviadas</a>
		</div>
	</form>
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	.event {
		margin-bottom: var(--space-3);
		font: 600 17px/24px var(--font-data);
	}
	form {
		margin-top: var(--space-4);
	}
	.field,
	legend {
		padding: 0;
		font: 600 16px/24px var(--font-data);
	}
	input[type='text'],
	input[type='search'],
	select,
	textarea {
		display: block;
		width: 100%;
		min-height: var(--size-touch);
		margin-top: var(--space-1);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	textarea {
		resize: vertical;
	}
	:disabled {
		opacity: 0.5;
	}
	.under {
		width: calc(100% - 36px) !important;
		margin-left: 36px;
	}
	fieldset {
		min-width: 0;
		margin: var(--space-3) 0 0;
		padding: 0;
		border: 0;
	}
	.teams {
		margin: 0 0 0 36px;
	}
	.list {
		height: 260px;
		margin-top: var(--space-2);
		padding: 0 var(--space-3);
		overflow-y: auto;
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	.choice {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: var(--size-touch);
		font: 500 16px/24px var(--font-data);
		overflow-wrap: anywhere;
	}
	.choice input {
		flex: none;
		width: 22px;
		height: 22px;
		margin: 0;
		accent-color: var(--action);
	}
	.wrong {
		min-height: 24px;
		color: var(--danger);
		font: 600 14px/20px var(--font-data);
	}
	/* This one takes two lines on a phone. */
	#link-wrong {
		min-height: 40px;
	}
	.help {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-3);
	}
	.buttons .button {
		min-height: var(--size-touch);
	}
	[aria-disabled='true'] {
		opacity: 0.6;
		cursor: default;
	}
	.retry {
		margin-top: var(--space-4);
	}
	.phone {
		margin: var(--space-4) 0;
		padding: var(--space-4);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-panel);
		background: var(--surface);
		overflow-wrap: anywhere;
	}
	.phone p {
		white-space: pre-line;
	}
	.phone small {
		color: var(--ink-muted);
	}
	.reach {
		font: 500 20px/28px var(--font-data);
	}
</style>
