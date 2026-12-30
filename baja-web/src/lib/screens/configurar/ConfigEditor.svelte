<!--
	One config: opened, changed, checked and saved. Every save goes through the
	review (ReviewDialog.svelte), which shows what it changes.

	`base` is what the config was when it was opened or last saved here. What
	the person typed is compared with it, and is never replaced unless they ask.

	After the event ends the same page only shows: the text, what is wrong with
	it, the history and the backups.
-->
<script lang="ts">
	import { site } from '#site';
	import { tick } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import EventEnded from '#lib/components/EventEnded.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import BackupsDialog from './BackupsDialog.svelte';
	import { configPath, KINDS, listAddress, newAddress, type ConfigAnswer, type ConfigPage, type Content, type Kind, type Problem } from './configApi.ts';
	import ConfigForm from './ConfigForm.svelte';
	import ConflictDialog from './ConflictDialog.svelte';
	import type { Ask, Checked } from './liveCheck.svelte.ts';
	import HistoryDialog from './HistoryDialog.svelte';
	import ReviewDialog from './ReviewDialog.svelte';
	import { problemsSummary, savedText, TYPED_MEANWHILE } from './texts.ts';
	import { askBeforeLosing, clock, sameContent } from './unsaved.ts';

	let { opened, kind }: { opened: ConfigPage; kind: Kind } = $props();

	const contentOf = ({ name, provas, text }: Content): Content => ({ name, provas, text });
	// svelte-ignore state_referenced_locally (a new config means a new component, see +page.svelte)
	const first = opened;
	/** As it was opened. When the event ends meanwhile, the save says so and what was typed stays. */
	const isLocked = first.event.finished;

	/** As the server last sent it. */
	let config = $state.raw<ConfigPage>(first);
	let base = $state.raw<Content>(contentOf(first));
	let version = $state(first.version);

	let name = $state(first.name);
	let provas = $state.raw<string[]>(first.provas);
	let text = $state(first.text);
	/** The older version the text came from, for the history. */
	let restored = $state<string | null>(null);

	let problems = $state.raw<Problem[]>(first.problems);
	/** What the problems are about. */
	let checked = $state.raw<Content>(contentOf(first));
	let checkedAt = $state('');
	let nameError = $state('');
	let message = $state('');
	let messageKind = $state<'plain' | 'good' | 'bad'>('plain');
	let busy = $state<'' | 'check' | 'save' | 'backup'>('');

	let review = $state.raw<ConfigAnswer | null>(null);
	let saveError = $state('');
	let conflict = $state.raw<ConfigAnswer['conflict']>(null);
	let window_ = $state<'' | 'history' | 'backups'>('');
	let backupMessage = $state('');
	let form = $state<ConfigForm>();

	const typed = $derived<Content>({ name, provas, text });
	const isChanged = $derived(!sameContent(typed, base));
	const note = $derived(!sameContent(typed, checked) ? 'O texto mudou depois desta conferência.' : checkedAt === '' ? 'Como está salvo agora.' : `Conferido às ${checkedAt}.`);
	const path = $derived(configPath(config.event.id, kind, config.id));
	askBeforeLosing(() => isChanged && !isLocked);

	function say(what: string, how: typeof messageKind = 'plain') {
		message = what;
		messageKind = how;
	}
	const messageOf = (cause: unknown) => (cause instanceof ApiError ? cause.message : 'Algo deu errado. Tente de novo.');

	function show(found: Problem[], about: Content) {
		problems = found;
		checked = about;
		checkedAt = clock();
	}

	async function check() {
		if (busy !== '') return;
		busy = 'check';
		nameError = '';
		say('');
		const sent = typed;
		try {
			const answer = await session.send<ConfigAnswer>('POST', path, { action: 'check', ...sent, version, changes: true });
			if (answer.result === 'conflict') {
				conflict = answer.conflict;
				return;
			}
			show(answer.problems, sent);
			const blocking = answer.problems.filter((problem) => problem.blocks);
			if (blocking.length === 0) {
				saveError = '';
				if (sameContent(typed, sent)) review = answer;
				else say(TYPED_MEANWHILE);
				return;
			}
			sayRefused(answer.problems);
			form?.goToProblem(blocking.find((problem) => problem.line !== null) ?? blocking[0]);
		} catch (cause) {
			if (cause instanceof ApiError && cause.fields.name) nameError = cause.fields.name;
			say(messageOf(cause), 'bad');
		} finally {
			busy = '';
		}
	}
	const sayRefused = (found: Problem[]) => say(`Nada foi salvo: ${problemsSummary(found)}.`, 'bad');

	/** The editors ask the same while somebody types. Without the version: a conflict is only news when saving. */
	const ask: Ask = ({ text: about, provas: read, asked }) =>
		session.problem !== null
			? Promise.reject(new Error('the login window would open by itself'))
			: session.send<ConfigAnswer>('POST', path, { action: 'check', name: base.name || config.id, provas: read, text: about, version: null, preview: asked });
	const onlive = (found: Problem[], about: Checked) => show(found, { name, provas: about.provas, text: about.text });

	async function save() {
		if (busy !== '') return;
		busy = 'save';
		saveError = '';
		const sent = typed;
		try {
			const answer = await session.send<ConfigAnswer>('POST', path, { action: 'save', ...sent, version, restored });
			if (answer.page !== null) {
				config = answer.page;
				version = answer.page.version;
				// The text stays as it was typed: the database keeps another order.
				base = sent;
				restored = null;
				// Of this same text, and stored now: none of them stops the next save.
				show(problems.map((problem) => ({ ...problem, blocks: false, is_new: false })), sent);
				review = null;
				say(savedText(answer, kind, clock()), 'good');
			} else if (answer.result === 'conflict') {
				review = null;
				await tick(); // one window closes before the other opens
				conflict = answer.conflict;
			} else {
				show(answer.problems, sent);
				review = null;
				sayRefused(answer.problems);
			}
		} catch (cause) {
			notSaved(messageOf(cause));
		} finally {
			busy = '';
		}
	}
	/** In the review; on the page when the person closed it meanwhile. */
	function notSaved(why: string) {
		if (review !== null) saveError = why;
		else say(why, 'bad');
	}

	/** Goes on with the person's text, now over what somebody else saved. */
	function keepMine() {
		const stored = conflict?.stored;
		if (!stored) return;
		base = contentOf(stored);
		version = stored.version;
		conflict = null;
		say('O seu texto continua aqui. Nada foi salvo ainda.');
		form?.focusText();
	}

	async function openStored() {
		try {
			const page = await session.get<ConfigPage>(path);
			config = page;
			version = page.version;
			restored = null;
			put(contentOf(page));
			base = contentOf(page);
			problems = page.problems;
			checked = base;
			checkedAt = '';
			conflict = null;
			say('Esta é a versão salva agora.');
		} catch (cause) {
			conflict = null;
			say(messageOf(cause), 'bad');
		}
	}

	function put(content: Content) {
		({ name, provas, text } = content);
	}

	/** Puts an older version in the editor, when the person asks for it. */
	function use(content: Content, origin: string) {
		if (isChanged && !isLocked && !confirm('O que você digitou e não salvou será trocado por esta versão. Continuar?')) return;
		put(content);
		restored = origin;
		window_ = '';
		say(isLocked ? `Versão antiga: ${origin}. Para ver a que está salva, abra esta página de novo.` : 'A versão está no editor. Nada foi salvo ainda.');
		form?.focusText();
	}

	async function changeBackup(action: 'keep_backup' | 'remove_backup', backup: string) {
		if (busy !== '') return;
		busy = 'backup';
		backupMessage = '';
		try {
			const answer = await session.send<ConfigAnswer>('POST', path, { action, ...typed, backup });
			if (answer.page === null) {
				backupMessage = 'Não foi guardado: o texto tem um erro de escrita no JSON.';
			} else {
				config = { ...config, backups: answer.page.backups };
				backupMessage = action === 'keep_backup' ? `Guardado como "${backup}".` : `"${backup}" foi apagado.`;
			}
		} catch (cause) {
			backupMessage = messageOf(cause);
		} finally {
			busy = '';
		}
	}

	const title = $derived(kind === 'menu' ? 'Menu do evento' : `${KINDS[kind]} ${config.id}`);
	const source = $derived(kind === 'resultado' ? config.id : `${config.event.id}_${config.id}`);
</script>

<svelte:head><title>{title} - Configurar - {site.name}</title></svelte:head>

<p class="back"><a href={listAddress(config.event.id)}>← {config.event.title}</a> <TestMark event={config.event} /></p>
<h1>{title}</h1>
{#if isLocked}<EventEnded />{/if}

<div class="tools" class:withSave={kind !== 'menu'}>
	<button type="button" class="button" onclick={() => (window_ = 'history')}>Histórico</button>
	{#if kind !== 'menu'}
		<button type="button" class="button" onclick={() => ((backupMessage = ''), (window_ = 'backups'))}>Backups</button>
		{#if !isLocked}<a class="button" href={newAddress(config.event.id, kind, source)}>Fazer uma cópia</a>{/if}
	{/if}
	<!-- These editors are taller than most screens: their button stays on top. -->
	{#if kind !== 'menu'}{@render saving()}{/if}
</div>

{#snippet saving()}
	<div class="save">
		{#if !isLocked}<button type="button" class="button primary" aria-disabled={busy === 'check'} onclick={check}>{busy === 'check' ? 'Conferindo…' : 'Conferir e salvar'}</button>{/if}
		<p class={messageKind} role="status">{message || (isChanged && !isLocked ? 'Há mudanças que ainda não foram salvas.' : '')}</p>
	</div>
{/snippet}
<ConfigForm
	bind:this={form}
	event={config.event.id}
	{kind}
	id={config.id}
	bind:name
	bind:provas
	bind:text
	eventProvas={config.event_provas}
	{problems}
	{checked}
	{note}
	{nameError}
	preview={first.preview}
	{ask}
	{onlive}
	{isLocked}
/>
{#if kind === 'menu'}{@render saving()}{/if}

<ReviewDialog answer={review} {kind} before={base} after={typed} busy={busy === 'save'} error={saveError} onsave={save} onclose={() => (review = null)} />
<ConflictDialog {conflict} opened={base} {typed} onkeep={keepMine} ondiscard={openStored} onclose={() => (conflict = null)} />
<HistoryDialog isOpen={window_ === 'history'} {config} {isLocked} onuse={use} onclose={() => (window_ = '')} />
<BackupsDialog
	isOpen={window_ === 'backups'}
	backups={config.backups}
	{typed}
	{isLocked}
	busy={busy === 'backup'}
	message={backupMessage}
	onuse={(older, from) => use({ ...typed, text: older }, from)}
	onkeep={(backup) => changeBackup('keep_backup', backup)}
	onremove={(backup) => changeBackup('remove_backup', backup)}
	onclose={() => (window_ = '')}
/>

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
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-4) 0;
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
	.withSave {
		align-items: center;
	}
	.withSave .save {
		flex: 1 1 340px;
		margin-top: 0;
	}
	/* Room for two lines, always there. */
	.save p {
		flex: 1 1 260px;
		min-height: 48px;
		align-content: center;
		color: var(--ink-muted);
	}
	.save .good {
		color: var(--ok);
	}
	.save .bad {
		color: var(--danger);
	}
</style>
