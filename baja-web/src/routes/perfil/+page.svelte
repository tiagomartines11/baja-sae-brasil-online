<!--
	/perfil: who the person is, for everybody who logs in. One card for each
	subject, edited in place. The server says which cards somebody has: a
	volunteer has more of them than somebody who never asked to be one.
-->
<script lang="ts">
	import { site } from '#site';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { askBeforeLeaving } from '#lib/screens/perfil/askBeforeLeaving.svelte.ts';
	import type { Card, Profile } from '#lib/screens/perfil/cards.ts';
	import HistoryCard from '#lib/screens/perfil/components/HistoryCard.svelte';
	import MoreEmails from '#lib/screens/perfil/components/MoreEmails.svelte';
	import PhotoCard from '#lib/screens/perfil/components/PhotoCard.svelte';
	import ProfileCard from '#lib/screens/perfil/components/ProfileCard.svelte';
	import AnswerList from '#lib/screens/voluntarios/components/AnswerList.svelte';
	import RegistrationClosed from '#lib/screens/voluntarios/components/RegistrationClosed.svelte';
	import WhoAreYou from '#lib/screens/voluntarios/components/WhoAreYou.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';

	const screen = loadScreen<Profile>(() => '/profile');
	const isUnknown = $derived(screen.error instanceof ApiError && screen.error.code === 'unknown_person');
	const isClosed = $derived(screen.error instanceof ApiError && screen.error.code === 'registration_closed');

	/** The saved card takes the place of the old one. The others are not touched, nor loaded again. */
	function put(saved: Card, sawPrivacy = privacyIsRecordedWith(saved)) {
		if (screen.data === null) return;
		const { top, privacy, cards } = screen.data;
		screen.data = {
			top: saved.code === 'identity' ? { ...top, ...namesOf(saved.data.name, saved.data.nickname) } : top,
			privacy: { ...privacy, was_seen: privacy.was_seen || sawPrivacy },
			cards: cards.map((card) => (card.code === saved.code ? saved : card))
		};
	}
	/** Saving a card records which policy was shown. Adding to the history does not. */
	const privacyIsRecordedWith = (saved: Card) => saved.code !== 'history';
	function namesOf(name: string, nickname: string | null) {
		const words = name.split(' ');
		return { name, call_me: nickname ?? words[0], initials: (words[0].charAt(0) + (words.length > 1 ? words[words.length - 1].charAt(0) : '')).toUpperCase() };
	}

	/** The cards with something typed and not saved. */
	const dirty = $state<Record<string, boolean>>({});
	let isAddingEmail = $state(false);
	askBeforeLeaving(() => isAddingEmail || Object.values(dirty).some(Boolean));

	let isDeleting = $state(false);
	async function deleteKept() {
		put((await session.send<{ card: Card }>('DELETE', '/profile/kept-answers', {})).card, false);
	}
</script>

<svelte:head><title>Meu perfil - {site.name}</title></svelte:head>

<div class="page">
	{#if isClosed}
		<h1>Meu perfil</h1>
		<RegistrationClosed />
	{:else if isUnknown}
		<h1>Meu perfil</h1>
		<WhoAreYou onfound={() => screen.reload()} onstarted={() => screen.reload()} />
	{:else}
		<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver o seu perfil.">
			{#snippet children({ top, privacy, cards }: Profile)}
				<div class="top">
					<span class="initials" aria-hidden="true">{top.initials}</span>
					<div>
						<h1>{top.name}</h1>
						{#if top.roles.length > 0}<p class="roles">{top.roles.join(', ')}</p>{/if}
						<!-- Its line is always there: saved below, it appears here and moves nothing. -->
						<p class="call-me">{top.call_me === top.name.split(' ')[0] ? '' : `Prefere ser chamado de ${top.call_me}`}</p>
					</div>
				</div>
				<div class="cards">
					{#each cards as card (card.code)}
						{#if card.code === 'history'}
							<HistoryCard {card} onsaved={(saved) => put(saved)} ondirty={(is) => (dirty[card.code] = is)} />
						{:else if card.code === 'photo'}
							<PhotoCard {card} {privacy} onsaved={(saved) => put(saved)} />
						{:else}
							<ProfileCard {card} {privacy} isBusyBelow={card.code === 'contact' && isAddingEmail} onsaved={(saved) => put(saved)} onnewer={(newer) => put(newer, false)} ondirty={(is) => (dirty[card.code] = is)}>
								{#snippet below(box)}
									{#if card.code === 'contact'}<MoreEmails {card} {box} bind:isAdding={isAddingEmail} onchanged={(changed) => put(changed, false)} />{/if}
									{#if card.code === 'preferences' && card.data.kept_answers.length > 0}
										<p class="kept">Você pediu para guardarmos isto para o próximo evento:</p>
										<AnswerList rows={card.data.kept_answers.map((kept, index) => ({ key: String(index), question: kept.question, lines: [kept.answer] }))} />
										<button type="button" class="as-link" onclick={() => (isDeleting = true)}>Apagar</button>
									{/if}
								{/snippet}
							</ProfileCard>
						{/if}
					{/each}
				</div>
				{#if privacy.url !== null}<p class="privacy"><a href={privacy.url} target="_blank" rel="noopener noreferrer">{privacy.title}<span class="visually-hidden"> (abre em outra aba)</span></a></p>{/if}
			{/snippet}
		</LoadedPage>
	{/if}
	{#if isDeleting}
		<ConfirmDialog title="Apagar as respostas guardadas?" confirmLabel="Apagar" confirm={deleteKept} onclose={() => (isDeleting = false)}>
			<p>Na próxima inscrição, você responde de novo.</p>
		</ConfirmDialog>
	{/if}
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		font: 700 28px/32px var(--font-display);
		overflow-wrap: anywhere;
	}
	/* Without the person's name, the title stands right above what the page says. */
	.page > h1 + :global(*) {
		margin-top: var(--space-3);
	}
	.top {
		display: flex;
		align-items: center;
		gap: var(--space-4);
		margin-bottom: var(--space-6);
	}
	.top p {
		color: var(--ink-muted);
	}
	.call-me {
		min-height: 24px;
	}
	.top .roles {
		color: var(--ink);
		font: 600 16px/24px var(--font-data);
	}
	.initials {
		display: grid;
		flex: none;
		place-items: center;
		width: 64px;
		height: 64px;
		border-radius: 50%;
		background: var(--plate);
		color: var(--on-plate);
		font: 700 26px/32px var(--font-display);
	}
	.cards {
		display: grid;
		gap: var(--space-4);
	}
	.kept {
		margin-top: var(--space-4);
	}
	.privacy {
		margin-top: var(--space-6);
		font-size: 15px;
	}
	.privacy a {
		display: inline-block;
		padding: 10px 0;
		color: var(--link);
	}
</style>
