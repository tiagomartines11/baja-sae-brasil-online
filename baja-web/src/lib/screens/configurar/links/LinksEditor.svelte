<!--
	The links of an event's page: put in, ordered, hidden and saved by who manages
	the event. docs/evento.md explains the rules.

	`base` is the list as it was opened or last saved here. What the person typed
	is compared with it, and is never replaced unless they ask.
-->
<script lang="ts">
	import { site } from '#site';
	import { tick } from 'svelte';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { problemOfAddress, problemOfName } from '#lib/eventLinks/rules.ts';
	import { SECTIONS, type Section } from '#lib/eventLinks/sections.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { eventPageAddress } from '#lib/site/navigation.ts';
	import { listAddress } from '../configApi.ts';
	import { askBeforeLosing, clock } from '../unsaved.ts';
	import { change, inOrder, move, sameLinks, toSend, type EditedLink } from './editing.ts';
	import LinkCard from './LinkCard.svelte';
	import LinksConflictDialog from './LinksConflictDialog.svelte';
	import LinksHistoryDialog from './LinksHistoryDialog.svelte';
	import LinksReviewDialog from './LinksReviewDialog.svelte';
	import { linksPath, type EventLinksAnswer, type EventLinksPage, type StoredLink } from './linksApi.ts';

	let { opened }: { opened: EventLinksPage } = $props();
	// svelte-ignore state_referenced_locally (another event means a new component, see +page.svelte)
	const first = opened;

	let nextKey = 0;
	const withKeys = (links: StoredLink[]): EditedLink[] => links.map((link) => ({ ...link, key: nextKey++ }));

	let stored = $state.raw<EventLinksPage>(first);
	let base = $state.raw<StoredLink[]>(first.links);
	let version = $state(first.version);
	let copiedFrom = $state(first.copied_from);
	let links = $state.raw<EditedLink[]>(withKeys(first.links));

	let showsProblems = $state(false);
	let message = $state('');
	let messageKind = $state<'plain' | 'good' | 'bad'>('plain');
	let isReviewing = $state(false);
	let isHistoryOpen = $state(false);
	let isBusy = $state(false);
	let saveError = $state('');
	let conflict = $state.raw<EventLinksAnswer['conflict']>(null);
	/** What "Remover" took away last, and the list as it was. */
	let removed = $state.raw<{ name: string; list: EditedLink[] } | null>(null);
	let list = $state<HTMLElement>();

	const typed = $derived(toSend(links));
	const isChanged = $derived(!sameLinks(typed, base));
	const event = $derived(stored.event);
	askBeforeLosing(() => isChanged);

	function say(what: string, how: typeof messageKind = 'plain') {
		message = what;
		messageKind = how;
	}
	function put(changed: EditedLink[]) {
		links = changed;
		removed = null;
		say('');
	}

	const cardOf = (key: number) => list?.querySelector<HTMLElement>(`[data-link="${key}"]`);

	async function add(section: Section) {
		const link: EditedLink = { key: nextKey++, section, name: '', address: '', visible: true };
		put(inOrder([...links, link]));
		await tick();
		cardOf(link.key)?.querySelector('input')?.focus();
	}
	async function moveLink(key: number, by: -1 | 1) {
		put(move(links, key, by));
		await tick();
		// Moving the card in the page takes the keyboard off its button.
		cardOf(key)?.querySelector<HTMLElement>(`[data-move="${by === -1 ? 'up' : 'down'}"]`)?.focus();
	}
	async function changeLink(key: number, changes: Partial<StoredLink>) {
		put(change(links, key, changes));
		if (changes.section === undefined) return;
		await tick();
		cardOf(key)?.querySelector('select')?.focus();
	}
	async function remove(link: EditedLink) {
		const before = { name: link.name.trim() || 'O link', list: links };
		put(links.filter((one) => one !== link));
		removed = before;
		await tick();
		list?.querySelector<HTMLElement>('[data-undo]')?.focus();
	}

	async function review() {
		const wrong = links.find((link) => problemOfName(link.name) !== '' || problemOfAddress(link.address) !== '');
		showsProblems = true;
		if (wrong) {
			say('Nada foi salvo: há um link para corrigir.', 'bad');
			await tick();
			cardOf(wrong.key)?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus();
			return;
		}
		say('');
		saveError = '';
		isReviewing = true;
	}

	function show(page: EventLinksPage) {
		stored = page;
		base = page.links;
		version = page.version;
		copiedFrom = page.copied_from;
	}

	async function save() {
		if (isBusy) return;
		isBusy = true;
		saveError = '';
		try {
			const answer = await session.send<EventLinksAnswer>('POST', linksPath(event.id), { links: typed, version });
			if (answer.page !== null) {
				show(answer.page);
				isReviewing = false;
				removed = null;
				showsProblems = false;
				say(answer.result === 'unchanged' ? 'Já estava salvo assim: nada mudou.' : `Salvo às ${clock()}. Na página do evento, a mudança aparece em até 5 minutos.`, 'good');
			} else if (answer.conflict !== null) {
				isReviewing = false;
				await tick(); // one window closes before the other opens
				conflict = answer.conflict;
			} else {
				saveError = answer.problems.map((problem) => `“${typed[problem.link]?.name}”: ${problem.message}`).join(' ');
			}
		} catch (cause) {
			const why = cause instanceof ApiError ? cause.message : 'Algo deu errado. Tente de novo.';
			// In the review; on the page when the person closed it meanwhile.
			if (isReviewing) saveError = why;
			else say(why, 'bad');
		} finally {
			isBusy = false;
		}
	}

	/** Goes on with the person's list, now over what somebody else saved. */
	function keepMine() {
		if (conflict === null) return;
		base = conflict.stored.links;
		version = conflict.stored.version;
		copiedFrom = conflict.stored.copied_from;
		conflict = null;
		say('A sua lista continua aqui. Nada foi salvo ainda.');
	}
	async function openStored() {
		conflict = null;
		try {
			const page = await session.get<EventLinksPage>(linksPath(event.id));
			show(page);
			put(withKeys(page.links));
			say('Estes são os links salvos agora.');
		} catch (cause) {
			say(cause instanceof ApiError ? cause.message : 'Algo deu errado. Tente de novo.', 'bad');
		}
	}
	function use(older: StoredLink[]) {
		if (isChanged && !confirm('O que você digitou e não salvou será trocado por esta versão. Continuar?')) return;
		isHistoryOpen = false;
		put(withKeys(older));
		say('A versão está na tela. Nada foi salvo ainda.');
	}
</script>

<svelte:head><title>Links do evento - Configurar - {site.name}</title></svelte:head>

<div class="page" bind:this={list}>
	<p class="back"><a href={listAddress(event.id)}>← {event.title}</a> <TestMark {event} /></p>
	<h1>Links do evento</h1>
	{#if copiedFrom !== null}
		<Notice kind="warn" title="Estes links vieram do evento {copiedFrom}">
			O público ainda não vê nenhum deles. Abra cada um, troque o que mudou neste ano e salve. Se está tudo certo, salve sem mudar nada.
		</Notice>
		<p class="checked"><button type="button" class="button" onclick={review}>Já conferi</button></p>
	{/if}
	<div class="tools">
		<button type="button" class="button" onclick={() => (isHistoryOpen = true)}>Histórico</button>
		<a class="button" href={eventPageAddress(event.id)}>Ver a página do evento</a>
	</div>

	{#each SECTIONS as { section, title } (section)}
		{@const own = links.filter((link) => link.section === section)}
		<section aria-labelledby="section-{section}">
			<h2 id="section-{section}">{title}</h2>
			{#if own.length > 0}
				<ol>
					{#each own as link, place (link.key)}
						<LinkCard
							{link}
							isFirst={place === 0}
							isLast={place === own.length - 1}
							{showsProblems}
							onchange={(changes) => changeLink(link.key, changes)}
							onmove={(by) => moveLink(link.key, by)}
							onremove={() => remove(link)}
						/>
					{/each}
				</ol>
			{:else}
				<p class="empty">Sem links, esta seção não aparece na página.</p>
			{/if}
			<button type="button" class="button" aria-label="Adicionar link em {title}" onclick={() => add(section)}>Adicionar link</button>
		</section>
	{/each}

	<div class="save">
		<button type="button" class="button primary" onclick={review}>Conferir e salvar</button>
		<p class={messageKind} role="status">
			{#if removed !== null}{removed.name} saiu da lista. Nada foi salvo ainda.{:else}{message || (isChanged ? 'Há mudanças que ainda não foram salvas.' : '')}{/if}
		</p>
		<button type="button" class="button" data-undo class:unused={removed === null} onclick={() => removed && put(removed.list)}>Desfazer</button>
	</div>
</div>

<LinksReviewDialog isOpen={isReviewing} before={base} after={typed} {copiedFrom} busy={isBusy} error={saveError} onsave={save} onclose={() => (isReviewing = false)} />
<LinksConflictDialog {conflict} opened={base} {typed} onkeep={keepMine} ondiscard={openStored} onclose={() => (conflict = null)} />
<LinksHistoryDialog isOpen={isHistoryOpen} event={event.id} history={stored.history} onuse={use} onclose={() => (isHistoryOpen = false)} />

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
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
	h2 {
		margin-bottom: var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
	.checked {
		margin-top: var(--space-3);
	}
	.tools {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin: var(--space-4) 0;
	}
	section {
		margin-top: var(--space-8);
	}
	ol {
		display: grid;
		gap: var(--space-3);
		margin: 0 0 var(--space-3);
		padding: 0;
		list-style: none;
	}
	.empty {
		margin-bottom: var(--space-3);
		color: var(--ink-muted);
	}
	/* Always at the bottom of the window: the list may be long. */
	.save {
		position: sticky;
		bottom: 0;
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-4);
		margin-top: var(--space-8);
		padding: var(--space-3) 0;
		border-top: 1px solid var(--line);
		background: var(--bg);
	}
	/* Room for two lines, always there. */
	.save p {
		flex: 1 1 200px;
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
	.unused {
		visibility: hidden;
	}
</style>
