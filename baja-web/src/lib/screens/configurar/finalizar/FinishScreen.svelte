<!--
	Ends an event, and opens it again. docs/evento.md, "Depois do fim", explains
	what is checked.

	NOTHING HERE MOVES BY ITSELF. `shown` is what the person is reading, and it
	only changes when they press something. An answer that is not the same waits
	in `next`, and the page says that there is something new.
-->
<script lang="ts">
	import { site } from '#site';
	import { tick } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { listAddress } from '../configApi.ts';
	import { count, when } from '../texts.ts';
	import { clock } from '../unsaved.ts';
	import Differences from './Differences.svelte';
	import EndedView from './EndedView.svelte';
	import { finishPath, recalculatePath, reopenPath, type FinishAnswer, type FinishPage } from './finishApi.ts';
	import { contentsText, needsAChoice, standing } from './finishView.ts';
	import KeptList from './KeptList.svelte';
	import Notices from './Notices.svelte';

	let { opened }: { opened: FinishPage } = $props();
	// svelte-ignore state_referenced_locally (another event means a new component, see +page.svelte)
	const first = opened;

	let shown = $state.raw<FinishPage>(first);
	/** Newer than what is shown. */
	let next = $state.raw<FinishPage | null>(null);
	/** Why the published points stay; null until the person decides so. */
	let kept = $state<string | null>(null);
	let reason = $state('');
	let reasonError = $state('');
	let reasonField = $state<HTMLTextAreaElement>();
	let isChecking = $state(false);
	let message = $state(`Conferido às ${clock()}.`);
	let asking = $state<'finish' | 'recalculate' | 'reopen' | null>(null);
	let reopenReason = '';
	let heading = $state<HTMLElement>();

	const event = $derived(shown.event);
	const check = $derived(shown.check);
	const stand = $derived(standing(shown, kept !== null));
	const hasChoice = $derived(check !== null && check.problems.length === 0 && needsAChoice(check));

	/** But for the time since each phone's last signal, which has a line of its own and moves nothing. */
	function isTheSame(one: FinishPage, other: FinishPage) {
		const [a, b] = [one, other].map((page) => JSON.stringify({ ...page, check: page.check?.fingerprint ?? null }));
		return a === b;
	}

	/** Only as the answer to a press. */
	async function showNext() {
		if (next === null) return;
		if (next.check?.fingerprint !== check?.fingerprint) kept = null;
		shown = next;
		next = null;
		message = `Conferido às ${clock()}.`;
		await tick();
		heading?.focus();
	}

	async function checkAgain() {
		if (next !== null) return showNext();
		isChecking = true;
		message = 'Conferindo. Pode levar até 10 segundos.';
		try {
			const page = await session.get<FinishPage>(finishPath(event.id));
			if (isTheSame(page, shown)) {
				shown = page;
				message = `Conferido às ${clock()}. Nada mudou.`;
			} else {
				next = page;
				message = `Conferido às ${clock()}. Há novidades: aperte para ver.`;
			}
		} catch (cause) {
			message = cause instanceof ApiError ? cause.message : 'Algo deu errado. Tente de novo.';
		} finally {
			isChecking = false;
		}
	}

	/** For the dialogs: throws, with what to say, when it was not done. What there is now is shown when they close. */
	async function send(path: string, body: Record<string, unknown>) {
		const answer = await session.send<FinishAnswer>('POST', path, body);
		next = answer.page ?? next;
		if (answer.result !== 'done') throw new ApiError(answer.message ?? 'Apareceu um problema, e nada foi salvo. Feche para ver.', 200, answer.result);
	}
	const finish = () => send(finishPath(event.id), { fingerprint: check?.fingerprint, keep: kept !== null, reason: kept ?? '' });
	const recalculate = () => send(recalculatePath(event.id), { provas: check?.points?.provas ?? [], counts: (check?.laps ?? []).map(({ id }) => id) });
	const reopen = () => send(reopenPath(event.id), { reason: reopenReason });

	function close() {
		asking = null;
		void showNext();
	}

	function keep() {
		reasonError = reason.trim() === '' ? 'Escreva por que os pontos publicados ficam.' : '';
		if (reasonError === '') kept = reason.trim();
		else reasonField?.focus();
	}

	const toRecalculate = $derived([...(check?.points?.groups ?? []).filter(({ kind }) => kind === 'prova').map(({ name }) => name), ...(check?.laps ?? []).map(({ name }) => name)]);
	const recalculated = $derived([...new Set(toRecalculate)].join(', ') || 'o evento');
</script>

<svelte:head><title>Finalizar evento - Configurar - {site.name}</title></svelte:head>

<div class="page">
	<p class="back"><a href={listAddress(event.id)}>← {event.title}</a> <TestMark {event} /></p>
	<h1 tabindex="-1" bind:this={heading}>Finalizar evento</h1>

	{#if shown.ended !== null}
		<div class="narrow">
			<EndedView
				ended={shown.ended}
				onreopen={(why) => {
					reopenReason = why;
					asking = 'reopen';
				}}
			/>
		</div>
	{:else}
		<div class="columns">
			<div class="read">
				<div class="standing {stand.kind}">
					<h2>{stand.title}</h2>
					<p>{stand.text}</p>
				</div>
				<div class="again">
					<button type="button" class="button" class:primary={next !== null} aria-disabled={isChecking} onclick={() => isChecking || checkAgain()}>{next === null ? 'Conferir de novo' : 'Ver o que mudou'}</button>
					<p role="status">{message}</p>
				</div>
				{#if shown.reopened !== null}
					<p class="muted">
						Reaberto em {when(shown.reopened.at)}, por {shown.reopened.by}: {shown.reopened.reason}
						{#if shown.saved_version !== null}<br />A versão {shown.saved_version} do resultado continua guardada.{/if}
					</p>
				{/if}
				{#if check !== null}
					{#if check.problems.length > 0}<Notices title="Problemas" notices={check.problems} event={event.id} kind="problem" />{/if}
					{#if check.warnings.length > 0}<Notices title="Avisos" notices={check.warnings} event={event.id} kind="warning" />{/if}
					<!-- With a problem, they may only come from it: a formula that can't be read empties a whole prova. -->
					{#if hasChoice}<Differences {check} />{/if}
				{/if}
			</div>

			{#if check !== null && check.problems.length === 0}
				<div class="decide">
					{#if hasChoice && kept === null}
						<section aria-labelledby="now-title">
							<h2 id="now-title">{check.points !== null ? 'Usar o cálculo de agora' : 'Usar a contagem'}</h2>
							<p>Os pontos mudam já, também para o público.</p>
							<button type="button" class="button" onclick={() => (asking = 'recalculate')}>Recalcular {recalculated}</button>
						</section>
						<section aria-labelledby="keep-title">
							<h2 id="keep-title">Ficar com os pontos publicados</h2>
							<p>Ficam como estão:</p>
							<KeptList {check} />
							<label for="keep-reason">Por quê? Fica guardado com o resultado.</label>
							<textarea id="keep-reason" class="input" rows="3" maxlength="500" bind:value={reason} bind:this={reasonField} aria-invalid={reasonError !== ''} aria-describedby="keep-error"></textarea>
							<p id="keep-error" class="error" role="alert">{reasonError}</p>
							<button type="button" class="button" onclick={keep}>Ficar com os publicados</button>
						</section>
					{:else}
						{#if hasChoice}
							<section aria-labelledby="kept-title">
								<h2 id="kept-title">Ficam os pontos publicados</h2>
								<KeptList {check} />
								<p>Motivo: {kept}</p>
								<button type="button" class="button" onclick={() => (kept = null)}>Mudar a escolha</button>
							</section>
						{/if}
						<section aria-labelledby="then-title">
							<h2 id="then-title">O que acontece</h2>
							<ul>
								<li>{contentsText(check.contents) === '' ? 'Nenhum resultado é guardado: o evento não tem.' : `O resultado é guardado: ${contentsText(check.contents)}.`}</li>
								<li>Notas, equipes, configurações, contagem, filas e timers param de mudar.</li>
								<li>Para mudar depois, é preciso reabrir o evento e dizer por quê.</li>
							</ul>
							<button type="button" class="button primary" onclick={() => (asking = 'finish')}>Finalizar evento</button>
						</section>
					{/if}
				</div>
			{/if}
		</div>
	{/if}
</div>

{#if asking === 'finish' && check !== null}
	<ConfirmDialog title="Finalizar {event.title}?" confirmLabel="Finalizar evento" busyLabel="Conferindo e guardando…" errorLines={4} confirm={finish} receipt="O evento foi finalizado." onclose={close}>
		<p>O evento é conferido mais uma vez. Se nada mudou, o resultado é guardado e o evento termina.</p>
		{#if check.warnings.length > 0}<p>{count(check.warnings.length, 'aviso fica guardado', 'avisos ficam guardados')} com o seu nome.</p>{/if}
		{#if kept !== null}
			<p>Ficam os pontos publicados:</p>
			<KeptList {check} />
		{/if}
	</ConfirmDialog>
{:else if asking === 'recalculate'}
	<ConfirmDialog title="Recalcular {recalculated}?" confirmLabel="Recalcular" busyLabel="Recalculando…" errorLines={3} confirm={recalculate} receipt="Os pontos foram calculados de novo." onclose={close}>
		<p>Os pontos publicados são trocados pelos de agora, e o público já vê os novos.</p>
	</ConfirmDialog>
{:else if asking === 'reopen'}
	<ConfirmDialog title="Reabrir {event.title}?" confirmLabel="Reabrir o evento" busyLabel="Reabrindo…" errorLines={3} confirm={reopen} receipt="O evento está aberto de novo." onclose={close}>
		<p>Notas, equipes e configurações voltam a poder mudar. Quando estiver pronto, finalize de novo: o resultado é guardado como outra versão.</p>
	</ConfirmDialog>
{/if}

<style>
	.page {
		max-width: 1040px;
		margin: 0 auto;
	}
	.back a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h1:focus {
		outline: none;
	}
	h2 {
		font: 600 18px/24px var(--font-data);
	}
	.narrow,
	.read,
	.decide {
		display: grid;
		gap: var(--space-6);
		align-content: start;
		min-width: 0;
	}
	.narrow {
		max-width: var(--size-prose);
	}
	.columns {
		display: grid;
		grid-template-columns: minmax(0, 1fr);
		gap: var(--space-6);
	}
	.standing {
		padding: var(--space-4);
		border-left: 4px solid var(--ok);
		background: var(--ok-soft);
	}
	.standing.stop {
		border-color: var(--danger);
		background: var(--danger-soft);
	}
	.again {
		display: grid;
		gap: var(--space-2);
	}
	/* Room for two lines, always there. */
	.again p {
		min-height: 48px;
		color: var(--ink-muted);
	}
	.muted {
		color: var(--ink-muted);
		overflow-wrap: anywhere;
	}
	.decide section {
		display: grid;
		gap: var(--space-3);
		padding: var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-panel);
		background: var(--surface);
		overflow-wrap: anywhere;
	}
	.decide ul {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding-left: var(--space-4);
	}
	.error {
		min-height: 24px;
		color: var(--danger);
	}
	@media (min-width: 960px) {
		.columns {
			grid-template-columns: minmax(0, 1fr) 360px;
			gap: var(--space-8);
		}
	}
</style>
