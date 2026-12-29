<!-- A new prova or resultado: empty, or a copy of another one, of this event or of another. -->
<script lang="ts">
	import { site } from '#site';
	import { goto } from '$app/navigation';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import {
		configPath,
		editAddress,
		KINDS,
		listAddress,
		listPath,
		newPath,
		sourceOf,
		type ConfigAnswer,
		type ConfigList,
		type ConfigPage,
		type Content,
		type NewKind,
		type Problem
	} from './configApi.ts';
	import ConfigForm from './ConfigForm.svelte';
	import { isSameConfig, type Ask, type Checked } from './liveCheck.svelte.ts';
	import ReviewDialog from './ReviewDialog.svelte';
	import { problemsSummary, TYPED_MEANWHILE } from './texts.ts';
	import { askBeforeLosing, clock, sameContent } from './unsaved.ts';

	let { list, kind, from }: { list: ConfigList; kind: NewKind; from: string | null } = $props();

	const EMPTY: Record<NewKind, Content> = {
		prova: { name: '', provas: [], text: '{\n  "inputs": [],\n  "pontos": {}\n}' },
		resultado: { name: '', provas: [], text: '{\n  "colunas": []\n}' }
	};

	// svelte-ignore state_referenced_locally (another address means a new component, see +page.svelte)
	let start = $state.raw<Content>(EMPTY[kind]);
	let id = $state('');
	let name = $state('');
	// svelte-ignore state_referenced_locally
	let provas = $state.raw<string[]>(start.provas);
	// svelte-ignore state_referenced_locally
	let text = $state(start.text);

	let sourceEvent = $state('');
	let sourceId = $state('');
	let sources = $state.raw<{ id: string; name: string }[]>([]);
	/** What the text in the editor is a copy of. */
	let copied = $state.raw<{ event: string; id: string } | null>(null);
	let sourceMessage = $state('');

	let problems = $state.raw<Problem[] | null>(null);
	let checked = $state.raw<Checked | null>(null);
	let note = $state('Ainda não conferido.');
	let errors = $state.raw<Record<string, string>>({});
	let message = $state('');
	let busy = $state(false);
	let review = $state.raw<ConfigAnswer | null>(null);
	let saveError = $state('');
	let reason = $state('');
	let created = false;
	let form = $state<ConfigForm>();
	const uid = $props.id();

	const typed = $derived<Content>({ name, provas, text });
	const isChanged = $derived(id !== '' || !sameContent(typed, start));
	askBeforeLosing(() => isChanged && !created);

	const messageOf = (cause: unknown) => (cause instanceof ApiError ? cause.message : 'Algo deu errado. Tente de novo.');

	async function chooseEvent(event: string) {
		sourceEvent = event;
		sourceId = '';
		sources = [];
		sourceMessage = '';
		if (event === '') return;
		try {
			const answer = event === list.event.id ? list : await session.get<ConfigList>(listPath(event));
			if (sourceEvent !== event) return;
			sources = kind === 'prova' ? answer.provas : answer.resultados;
			if (sources.length === 0) sourceMessage = 'Não há nada para copiar neste evento.';
		} catch (cause) {
			if (sourceEvent === event) sourceMessage = cause instanceof ApiError && cause.code === 'forbidden' ? 'Você não pode configurar este evento.' : messageOf(cause);
		}
	}

	async function chooseSource(chosen: string) {
		const before = sourceId;
		sourceId = chosen;
		if (chosen === '') return;
		if (!sameContent(typed, start) && !confirm('O texto que está no editor será trocado pela cópia. Continuar?')) {
			sourceId = before;
			return;
		}
		const event = sourceEvent;
		sourceMessage = 'Copiando…';
		try {
			const source = await session.get<ConfigPage>(configPath(event, kind, chosen));
			if (sourceId !== chosen) return;
			start = { name: source.name, provas: source.provas, text: source.text };
			({ name, provas, text } = start);
			copied = { event, id: chosen };
			problems = null;
			checked = null;
			note = 'Ainda não conferido.';
			sourceMessage = `O texto abaixo é uma cópia de ${source.name || chosen}.`;
		} catch (cause) {
			if (sourceId === chosen) sourceMessage = messageOf(cause);
		}
	}

	// The address said what to copy: "Fazer uma cópia".
	$effect.pre(() => {
		const source = from === null ? null : sourceOf(from, kind);
		if (source === null || copied !== null || sourceEvent !== '') return;
		void chooseEvent(source.event).then(() => chooseSource(source.id));
	});

	async function send(action: 'check' | 'create') {
		if (busy) return;
		busy = true;
		errors = {};
		message = saveError = '';
		const sent = typed;
		try {
			const answer = await session.send<ConfigAnswer>('POST', newPath(list.event.id, kind), { action, id, ...typed, copied_from: copied, ...(action === 'create' ? { reason: reason.trim() || null } : {}) });
			if (answer.page !== null) {
				created = true;
				await goto(editAddress(list.event.id, kind, answer.page.id));
				return;
			}
			if (answer.result === 'exists') {
				review = null;
				errors = { id: 'Já existe um com este código neste evento.' };
				message = 'Nada foi criado: o código já existe.';
				return;
			}
			if (answer.result === 'reason_needed') {
				saveError = 'O evento está finalizado. Diga o motivo.';
				return;
			}
			problems = answer.problems;
			checked = sent;
			note = `Conferido às ${clock()}.`;
			const blocking = answer.problems.filter((problem) => problem.blocks);
			if (blocking.length === 0) {
				if (sameContent(typed, sent)) review = answer;
				else message = TYPED_MEANWHILE;
				return;
			}
			review = null;
			message = `Nada foi criado: ${problemsSummary(answer.problems)}.`;
			form?.goToProblem(blocking.find((problem) => problem.line !== null) ?? blocking[0]);
		} catch (cause) {
			if (cause instanceof ApiError) errors = cause.fields;
			if (review !== null) saveError = messageOf(cause);
			else message = messageOf(cause);
		} finally {
			busy = false;
		}
	}
	/** The editors ask while somebody types, also before the new one has a code and a name. */
	const ask: Ask = ({ text: about, provas: read, asked }) =>
		session.problem !== null
			? Promise.reject(new Error('the login window would open by itself'))
			: session.send<ConfigAnswer>('POST', newPath(list.event.id, kind), { action: 'check', id: null, name: '', provas: read, text: about, copied_from: copied, preview: asked });
	function onlive(found: Problem[], about: Checked) {
		problems = found;
		checked = about;
		note = isSameConfig(about, { text, provas }) ? `Conferido às ${clock()}.` : 'O texto mudou depois desta conferência.';
	}

	const title = $derived(kind === 'prova' ? 'Nova prova' : 'Novo resultado');
</script>

<svelte:head><title>{title} - Configurar - {site.name}</title></svelte:head>

<p class="back"><a href={listAddress(list.event.id)}>← {list.event.title}</a></p>
<h1>{title}</h1>
{#if list.event.finished}
	<Notice kind="warn" title="Este evento está finalizado">Para criar algo nele será preciso dizer o motivo.</Notice>
{/if}

<div class="fields">
	<div>
		<label for="{uid}-event">Copiar do evento</label>
		<select id="{uid}-event" value={sourceEvent} onchange={(event) => chooseEvent(event.currentTarget.value)}>
			<option value="">Não copiar: começar em branco</option>
			{#each list.events as event (event.id)}<option value={event.id}>{event.title}</option>{/each}
		</select>
	</div>
	<div>
		<label for="{uid}-source">{KINDS[kind]} a copiar</label>
		<select id="{uid}-source" value={sourceId} disabled={sources.length === 0} onchange={(event) => chooseSource(event.currentTarget.value)}>
			<option value="">Escolha</option>
			{#each sources as source (source.id)}<option value={source.id}>{source.id} · {source.name}</option>{/each}
		</select>
	</div>
	<p class="message" role="status">{sourceMessage}</p>
	<div>
		<label for="{uid}-id">Código{kind === 'resultado' ? `, depois de ${list.event.id}_` : ''}</label>
		<input
			id="{uid}-id"
			type="text"
			maxlength="3"
			value={id}
			oninput={(event) => (id = event.currentTarget.value = event.currentTarget.value.toUpperCase())}
			autocomplete="off"
			autocapitalize="characters"
			aria-describedby="{uid}-id-help"
			aria-invalid={errors.id !== undefined}
		/>
		<p class="help" class:bad={errors.id !== undefined} id="{uid}-id-help">{errors.id ?? '1 a 3 letras ou números. Não muda depois.'}</p>
	</div>
</div>

<ConfigForm bind:this={form} event={list.event.id} {kind} id={null} preview={null} {ask} {onlive} bind:name bind:provas bind:text eventProvas={list.event_provas} {problems} {checked} {note} nameError={errors.name ?? ''} />

<div class="save">
	<button type="button" class="button primary" aria-disabled={busy} onclick={() => send('check')}>{busy && review === null ? 'Conferindo…' : 'Conferir e criar'}</button>
	<p role="status">{message}</p>
</div>

<ReviewDialog answer={review} {kind} before={null} after={typed} finished={list.event.finished} bind:reason {busy} error={saveError} onsave={() => send('create')} onclose={() => (review = null)} />

<style>
	.back a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
	h1 {
		margin-bottom: var(--space-3);
		font: 700 32px/40px var(--font-display);
	}
	.fields {
		display: grid;
		gap: var(--space-3) var(--space-4);
		margin-top: var(--space-4);
	}
	@media (min-width: 720px) {
		.fields {
			grid-template-columns: repeat(2, minmax(0, 480px));
		}
		.message {
			grid-column: 1 / -1;
		}
	}
	label {
		font: 600 16px/24px var(--font-data);
	}
	select,
	input {
		display: block;
		width: 100%;
		min-height: 44px;
		margin-top: var(--space-1);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 500 16px/24px var(--font-data);
	}
	select:disabled {
		opacity: 0.6;
	}
	.message,
	.help {
		min-height: 24px;
		color: var(--ink-muted);
		font-size: 15px;
	}
	.help.bad,
	.save p {
		color: var(--danger);
	}
	.save {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-4);
		margin-top: var(--space-4);
	}
	.save .button {
		min-width: 176px;
	}
	.save p {
		flex: 1 1 260px;
		min-height: 48px;
		align-content: center;
	}
</style>
