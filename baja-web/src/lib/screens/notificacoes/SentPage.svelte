<!--
	"Notificações enviadas": every message of an event, whoever or whatever
	sent it, and what became of it. Where nothing is sent for real, it says so,
	and lets this device be one of the few that receive.
-->
<script lang="ts">
	import { onMount, untrack } from 'svelte';
	import type { NotificationDeviceAnswer, NotificationSent, NotificationsSent } from '#lib/api/appClient.ts';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { OTHER_PERSON, session } from '#lib/session/session.svelte.ts';
	import { loadNotifications } from './notificationsApi.ts';
	import { audienceText, devicesText, KIND_NAMES, resultDetails, resultText, whenText } from './texts.ts';
	import { sentenceFor, ThisDevice } from './thisDevice.svelte.ts';

	let { evt }: { evt: string } = $props();

	let kind = $state<'' | 'queue' | 'score' | 'general'>('');
	let answer = $state.raw<NotificationsSent | null>(null);
	let messages = $state.raw<NotificationSent[]>([]);
	let error = $state.raw<ApiError | null>(null);
	let isAsking = $state(false);
	let newest = 0;

	/** @param before asks for the ones older than this message, and adds them to the list */
	async function load(before: number | null = null) {
		const question = ++newest;
		isAsking = true;
		try {
			const filter = `${kind === '' ? '' : `&kind=${kind}`}${before === null ? '' : `&before=${before}`}`;
			const loaded = await session.get<NotificationsSent>(`/notifications/sent?evt=${evt}${filter}`);
			if (question !== newest) return;
			answer = loaded;
			messages = before === null ? loaded.messages : [...messages, ...loaded.messages];
			error = null;
		} catch (cause) {
			if (question === newest) error = cause instanceof ApiError ? cause : new ApiError('Não foi possível carregar.', 0, null);
		} finally {
			if (question === newest) isAsking = false;
		}
	}
	onMount(() => void load());
	const ownerIsBack = $derived(error?.code === OTHER_PERSON && session.problem === null);
	$effect(() => {
		if (ownerIsBack) untrack(() => load());
	});

	// ---- This device receives for real ------------------------------------------

	const device = new ThisDevice();
	let isChanging = $state(false);
	let said = $state('');

	async function receive(really: boolean) {
		if (isChanging) return;
		isChanging = true;
		said = '';
		try {
			if (device.status !== 'on') await device.check((await loadNotifications(evt)).public_key);
			if (device.status !== 'on' || device.address === null) {
				said = 'Ligue antes as notificações neste aparelho, na página Notificações.';
				return;
			}
			const changed = await session.send<NotificationDeviceAnswer>('POST', `/notifications/device/really?evt=${evt}`, { address: device.address, really });
			await device.receive(changed.device);
			said = really ? 'Este aparelho agora recebe de verdade.' : 'Este aparelho não recebe mais de verdade.';
			await load();
		} catch (cause) {
			said = sentenceFor(cause);
		} finally {
			isChanging = false;
		}
	}
</script>

<h1>Notificações enviadas</h1>

{#if answer === null && error !== null}
	{#if error.httpStatus === 403 && error.code !== OTHER_PERSON}
		<Notice kind="warn" title="Você não vê as notificações deste evento">Se deveria, fale com quem organiza o evento. <a href="/">Ver os meus eventos</a></Notice>
	{:else}
		<Notice kind="danger" title="Não foi possível abrir a página">{error.message}</Notice>
		<button type="button" class="button retry" onclick={() => load()}>Tentar de novo</button>
	{/if}
{:else if answer === null}
	<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 420px"></span></div>
{:else}
	<p class="event">{answer.event.title} <TestMark event={answer.event} /></p>
	<div class="notices">
		{#if answer.capture}
			<Notice kind="warn" title="Modo captura: nada sai daqui">
				{answer.test_devices === 0 ? 'Nenhum aparelho recebe de verdade.' : `Só ${devicesText(answer.test_devices)} de teste ${answer.test_devices === 1 ? 'recebe' : 'recebem'} de verdade.`}
			</Notice>
			<div class="buttons">
				<button type="button" class="button" aria-disabled={isChanging} onclick={() => receive(true)}>Receber de verdade neste aparelho</button>
				<button type="button" class="button quiet" aria-disabled={isChanging} onclick={() => receive(false)}>Parar de receber</button>
			</div>
			<p class="said" role="status">{said}</p>
		{/if}
		{#if !answer.worker_alive}
			<Notice kind="danger" title="O envio está parado">Nenhuma notificação está saindo agora. As que valem a pena saem quando ele voltar. Avise quem cuida do sistema.</Notice>
		{/if}
	</div>

	<div class="tools">
		<select aria-label="Tipo" bind:value={kind} onchange={() => load()}>
			<option value="">Todos os tipos</option>
			<option value="queue">Fila</option>
			<option value="score">Pontuação</option>
			<option value="general">Geral</option>
		</select>
		<button type="button" class="button" aria-disabled={isAsking} onclick={() => load()}>Atualizar</button>
		<a class="button" href="/notificacoes/enviar?evt={evt}">Enviar uma</a>
	</div>
	<p class="said danger" role="status">{error?.message ?? ''}</p>

	{#if messages.length === 0}
		<p class="help">Nenhuma notificação. Elas ficam aqui por 180 dias.</p>
	{:else}
		<ul>
			{#each messages as message (message.id)}
				<li>
					<details>
						<summary>
							<span class="line">{whenText(message.at_ms)} · {KIND_NAMES[message.kind]}{message.captured_mode ? ' · captura' : ''}</span>
							<strong>{message.title}</strong>
							<span class="line">{audienceText(message.teams)} · {resultText(message)}</span>
						</summary>
						<p class="text">{message.text}</p>
						<p class="line">Abre <a href={message.link}>{message.link}</a></p>
						{#if message.author !== null}<p class="line">Escrita por {message.author}</p>{/if}
						<dl>
							{#each resultDetails(message) as { text, count } (text)}
								<div><dt>{text}</dt><dd>{count.toLocaleString('pt-BR')}</dd></div>
							{/each}
						</dl>
					</details>
				</li>
			{/each}
		</ul>
		{#if answer.has_more}
			<button type="button" class="button retry" aria-disabled={isAsking} onclick={() => load(messages.at(-1)?.id)}>Mostrar mais antigas</button>
		{/if}
	{/if}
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
	.notices {
		display: grid;
		gap: var(--space-3);
	}
	.buttons,
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
	}
	.tools {
		margin-top: var(--space-4);
	}
	.button {
		min-height: var(--size-touch);
	}
	[aria-disabled='true'] {
		opacity: 0.6;
		cursor: default;
	}
	.retry {
		margin-top: var(--space-4);
	}
	select {
		min-height: var(--size-touch);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	.said {
		min-height: 24px;
		font: 600 15px/24px var(--font-data);
	}
	.said.danger {
		color: var(--danger);
	}
	.help {
		color: var(--ink-muted);
	}
	ul {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		border-radius: var(--radius-control);
		background: var(--surface);
		overflow-wrap: anywhere;
	}
	summary {
		display: block;
		padding: var(--space-3) var(--space-4);
		cursor: pointer;
	}
	summary strong {
		display: block;
		font: 600 17px/24px var(--font-data);
	}
	details > :not(summary) {
		margin: 0;
		padding: 0 var(--space-4) var(--space-3);
	}
	.line {
		color: var(--ink-muted);
		font: 500 15px/22px var(--font-data);
	}
	.line a {
		color: var(--link);
	}
	.text {
		white-space: pre-line;
	}
	dl div {
		display: flex;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-1) 0;
		border-top: 1px solid var(--line);
	}
	dd {
		margin: 0;
		font: 600 16px/24px var(--font-data);
	}
</style>
