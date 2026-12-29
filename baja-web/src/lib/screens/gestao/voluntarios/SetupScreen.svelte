<!--
	An event being set up: every sign-up with its parts, and what is missing in
	each before it can open. The steps lead to pages of their own.
-->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { dayRange } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import EventAudience from './components/EventAudience.svelte';
	import LinkEventDialog from './components/LinkEventDialog.svelte';
	import SetupNotes from './components/SetupNotes.svelte';
	import { campaignLine, closingLine, eventDays, openingLine, setupAddress, setupRoundAddress, signedUpLine, type SetupCampaign, type SetupEvent, type SetupOverview, type SetupStatus } from './setup.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, event }: { program: ManagedProgram; event: SetupEvent } = $props();
	const screen = loadScreen<SetupOverview>(() => `${API}/setup/event?prog=${program.id}&event=${event.id}`);

	let asked = $state.raw<{ what: 'open' | 'close'; campaign: SetupCampaign; status: SetupStatus } | null>(null);
	/** What came back, until the window closes: only then the page changes. */
	let news = $state.raw<SetupOverview | null>(null);
	/** Any part that may still change its event: the list is the same for all. */
	let linking = $state<number | null>(null);

	async function decide(what: 'open' | 'close', campaign: number) {
		news = await session.send<SetupOverview>('POST', `${API}/setup/${what}?prog=${program.id}`, { event: campaign });
	}
	function closed() {
		asked = null;
		if (news !== null) screen.data = news;
		news = null;
	}
	function linked(now: SetupOverview | null) {
		linking = null;
		if (now !== null) screen.data = now;
	}
	const roundsOf = ({ campaigns }: SetupEvent) => campaigns.flatMap(({ rounds }) => rounds);
	const linkable = (now: SetupEvent) => roundsOf(now).find(({ published_at }) => published_at === null)?.id ?? null;
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children({ event: now, may_decide, status }: SetupOverview)}
		<p class="days">{eventDays(now)}</p>
		<nav class="steps" aria-label="Preparar este evento">
			<a class="button" href={setupAddress(program.id, now.id, 'datas')}>Datas e nomes</a>
			<a class="button" href={setupAddress(program.id, now.id, 'textos')}>Textos e e-mails</a>
			<a class="button" href={setupAddress(program.id, now.id, 'novo')}>Novo evento a partir deste</a>
		</nav>
		<p class="linked">
			{#if now.linked_event !== null}Vinculado ao evento {now.linked_event} do site.{:else}Ainda sem um evento no site para todas as partes.{/if}
			{#if linkable(now) !== null}<button type="button" class="as-link" onclick={() => (linking = linkable(now))}>{now.linked_event === null ? 'Escolher o evento' : 'Trocar o evento'}</button>{/if}
		</p>

		{#each now.campaigns as campaign, index (campaign.id)}
			{@const its = status[index]}
			<section aria-labelledby="campaign-{campaign.id}">
				<h2 id="campaign-{campaign.id}">{campaign.name}</h2>
				<p>{campaignLine(campaign, new Date())}</p>
				{#if campaign.state !== 'rascunho'}<p class="muted">{signedUpLine(its)}</p>{/if}

				{#if its.missing.length > 0}
					<h3>Falta para abrir</h3>
					<SetupNotes notes={its.missing} program={program.id} event={now.id} onlink={() => (linking = linkable(now))} />
				{/if}
				{#if its.check.length > 0}
					<h3>Vale conferir <span class="muted">(não impede abrir)</span></h3>
					<SetupNotes notes={its.check} program={program.id} event={now.id} onlink={() => (linking = linkable(now))} />
				{/if}

				<h3>Partes</h3>
				<ul>
					{#each campaign.rounds as round (round.id)}
						<li>
							<span><strong>{round.name}</strong> <span class="muted">{dayRange(round.from, round.to)}</span></span>
							<a href={setupRoundAddress(program.id, now.id, round.id)}>Atividades e itens<span class="visually-hidden"> de {round.name}, {campaign.name}</span></a>
						</li>
					{/each}
				</ul>
				<EventAudience {program} event={campaign} onchanged={() => screen.reload()} />

				<div class="decide">
					{#if its.may_close}
						<button type="button" class="button" onclick={() => (asked = { what: 'close', campaign, status: its })}>Encerrar as inscrições agora</button>
					{:else if campaign.state === 'aberta' && campaign.rounds.every(({ published_at }) => published_at === null)}
						<!-- Closed by its own date. Whoever decides sees the way back; to the others there is nothing to say. -->
						{#if may_decide}<p class="muted">Para abrir de novo, mude a data em que fecham, em <a href={setupAddress(program.id, now.id, 'datas')}>Datas e nomes</a>.</p>{/if}
					{:else if may_decide && its.may_open}
						<button type="button" class="button primary" onclick={() => (asked = { what: 'open', campaign, status: its })}>{campaign.state === 'encerrada' ? 'Abrir as inscrições de novo' : 'Abrir as inscrições'}</button>
					{:else if may_decide && its.missing.length > 0}
						<button type="button" class="button primary" disabled>Abrir as inscrições</button>
						<p class="muted">Primeiro resolva o que falta, acima.</p>
					{:else if !may_decide}
						<p class="muted">Só o RH de voluntários abre e encerra as inscrições.</p>
					{:else}
						<p class="muted">O resultado já foi publicado: as inscrições não abrem de novo.</p>
					{/if}
				</div>
			</section>
		{/each}
	{/snippet}
</LoadedPage>

{#if asked !== null}
	{@const { what, campaign, status } = asked}
	<ConfirmDialog
		title={what === 'open' ? `Abrir as inscrições de ${campaign.name}?` : `Encerrar as inscrições de ${campaign.name} agora?`}
		confirmLabel={what === 'open' ? 'Abrir' : 'Encerrar'}
		errorLines={3}
		confirm={() => decide(what, campaign.id)}
		receipt={what === 'open' ? 'Pronto. As inscrições foram abertas.' : 'Pronto. As inscrições foram encerradas.'}
		onclose={closed}
	>
		<p>{what === 'open' ? openingLine(campaign, new Date()) : closingLine(status)}</p>
		{#if what === 'open' && status.check.length > 0}<p>Ainda vale conferir: {status.check.length === 1 ? 'uma coisa, que está' : `${status.check.length} coisas, que estão`} na página.</p>{/if}
	</ConfirmDialog>
{/if}
{#if linking !== null}<LinkEventDialog program={program.id} round={linking} whole={event.id} onclose={linked} />{/if}

<style>
	.days {
		font: 600 18px/28px var(--font-data);
	}
	.steps {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		margin: var(--space-4) 0;
	}
	.linked {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: 0 var(--space-4);
		min-height: 44px;
		margin-bottom: var(--space-4);
	}
	section {
		max-width: 760px;
		padding: var(--space-6) 0;
		border-top: 1px solid var(--line-strong);
	}
	h2 {
		font: 600 20px/28px var(--font-data);
	}
	h3 {
		margin: var(--space-4) 0 0;
		font: 600 16px/24px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
		font-weight: 400;
	}
	ul {
		margin: var(--space-1) 0 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: 0 var(--space-4);
		padding: var(--space-1) 0;
		border-top: 1px solid var(--line);
	}
	li a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
	.decide {
		margin-top: var(--space-6);
	}
	.decide a {
		color: var(--link);
	}
	.decide .button + .muted {
		margin-top: var(--space-2);
	}
</style>
