<!--
	/voluntarios: for a visitor, what volunteers do and which events are open.
	For somebody we know, where they stand, what to do first, and a button in
	each event they can sign up for.
-->
<script lang="ts">
	import { site } from '#site';
	import { tick } from 'svelte';
	import { goto } from '$app/navigation';
	import Notice from '#lib/components/Notice.svelte';
	import { activitiesPath } from '#lib/screens/voluntarios/activities.ts';
	import EventInvitation from '#lib/screens/voluntarios/components/EventInvitation.svelte';
	import PartList from '#lib/screens/voluntarios/components/PartList.svelte';
	import RegistrationClosed from '#lib/screens/voluntarios/components/RegistrationClosed.svelte';
	import WhoAreYou from '#lib/screens/voluntarios/components/WhoAreYou.svelte';
	import { eventStep, nextStep, nothingToDo, notSignedUp, registrationText, signupLinkText, signupPath, REGISTRATION_PATH, VOLUNTEER_PATH, type Overview } from '#lib/screens/voluntarios/nextStep.ts';
	import { PROFILE_PATH } from '#lib/screens/perfil/cards.ts';
	import MissingFirst from '#lib/screens/perfil/components/MissingFirst.svelte';
	import { MissingData } from '#lib/screens/perfil/missingData.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';

	const screen = loadScreen<Overview>(() => '/volunteer', { isPublic: true });

	/** Which sign-up is theirs depends on their education, and we do not know it. */
	const education = $derived(screen.data?.me?.education ?? null);
	const askedEducation = $derived(education === null ? null : new MissingData([education.card], [{ card: 'education', field: 'items', reason: 'missing', message: '', why: '' }]));

	async function showTheirs() {
		screen.data = await session.get<Overview>('/volunteer').catch(() => screen.data);
		await tick();
		document.querySelector<HTMLElement>('.next a.primary, .events a')?.focus();
	}

	/** Their account was connected just now, by itself. */
	let wasFound = $state(false);
	function found() {
		wasFound = true;
		screen.reload();
	}
</script>

<svelte:head>
	<title>Voluntários - {site.name}</title>
	<meta name="description" content="Seja voluntário nas competições {site.name}: veja as inscrições abertas e participe." />
</svelte:head>

<div class="page">
	<h1>Voluntários</h1>
	<LoadedPage {screen} visitorText="">
		{#snippet children(overview: Overview)}
			{#if !overview.registration_open}
				{@render whatVolunteersDo()}
				<RegistrationClosed />
				{@render contact(overview)}
			{:else if session.status !== 'loggedIn'}
				{@render visitor(overview)}
			{:else if overview.me !== null}
				<!-- Once their education is known, the page is another one. -->
				{#key overview.me.education === null}{@render known(overview, overview.me)}{/key}
			{:else}
				<WhoAreYou onfound={found} onstarted={() => goto(REGISTRATION_PATH)} />
			{/if}
		{/snippet}
	</LoadedPage>
</div>

{#snippet whatVolunteersDo()}
	<p class="lead">O {site.name} acontece graças a quem é voluntário. São eles que avaliam os projetos, cuidam das provas e fazem o evento andar.</p>
	<ul class="what">
		<li><strong>No evento:</strong> você ajuda nas provas e avaliações, nos dias em que puder.</li>
		<li><strong>De casa:</strong> você lê e avalia os relatórios das equipes.</li>
	</ul>
{/snippet}

{#snippet visitor(overview: Overview)}
	{@render whatVolunteersDo()}
	{#if overview.open_events.length > 0}
		{@render openEvents(overview.open_events)}
	{:else}
		<Notice title="Nenhuma inscrição aberta agora">Você já pode fazer o seu cadastro. Quando as inscrições abrirem, falta só dizer quando pode ajudar.</Notice>
	{/if}
	<p class="actions"><a class="button primary" href={loginAddress(VOLUNTEER_PATH)}>Quero ser voluntário</a></p>
	<p class="note">Já é voluntário? Use o mesmo botão para entrar.</p>
	{@render contact(overview)}
{/snippet}

{#snippet known(overview: Overview, me: NonNullable<Overview['me']>)}
	{@const step = nextStep(me, overview.open_events)}
	{@const about = registrationText(me.registration)}
	{@const nothing = nothingToDo(me, overview.open_events)}
	<p class="lead">Olá, {me.first_name}.{#if wasFound}&nbsp;Encontramos o seu cadastro.{/if}</p>

	{#if me.registration !== null && about !== null}
		<section class="card">
			<h2>Meu cadastro</h2>
			<p class="state" class:good={me.registration.state === 'aprovado'}>{me.registration.label}</p>
			<p>{about}</p>
			{#if me.registration.message !== null}<blockquote>{me.registration.message}</blockquote>{/if}
			{#if me.registration.state === 'recusado' && overview.contact !== null}<p>Se tiver dúvidas, escreva para {overview.contact}.</p>{/if}
		</section>
	{/if}

	{#if me.photo_removed !== null}
		<div class="next">
			<Notice kind="warn" title="O RH retirou a sua foto">Motivo: {me.photo_removed}</Notice>
			<p class="note">O seu cadastro e as suas inscrições continuam valendo. Falta só outra foto.</p>
			<a class="button" href={PROFILE_PATH}>Enviar outra foto</a>
		</div>
	{:else if me.photo_changed !== null}
		<div class="next">
			<Notice title="O RH escolheu outra foto para o seu cadastro">Motivo: {me.photo_changed}</Notice>
			<p class="note">Você não precisa fazer nada. Se preferir outra foto, troque no seu perfil.</p>
			<a class="button" href={PROFILE_PATH}>Ver a foto</a>
		</div>
	{/if}

	{#if me.cpf_asked_again}
		<div class="next">
			<Notice kind="warn" title="Falta o seu CPF">Confira o número no documento e escreva o seu CPF de novo, em “Identificação”.</Notice>
			<a class="button" href={PROFILE_PATH}>Abrir o meu perfil</a>
		</div>
	{/if}

	{#if education !== null && askedEducation !== null}
		<section class="next">
			<p>Há inscrições diferentes para quem já é formado e para quem ainda não é. Conte a sua formação, e mostramos a sua.</p>
			<MissingFirst asked={askedEducation} privacy={education.privacy} onsaved={showTheirs} />
		</section>
	{:else if step !== null}
		<section class="next">
			<p>{step.reason}</p>
			<a class="button primary" href={step.address}>{step.label}</a>
		</section>
	{:else if me.registration?.state !== 'recusado' && nothing !== null}
		<p class="next">{nothing}</p>
	{/if}

	{@const signups = me.signups.filter((signup) => signup.state !== 'draft')}
	{#if signups.length > 0}<h2 class="mine">Minhas inscrições</h2>{/if}
	{#each signups as signup (signup.event.code)}
		{@const changes = eventStep(signup.event, me)}
		<section class="card">
			<h3>{signup.event.name}</h3>
			{#if signup.state === 'withdrawn'}<p>Você desistiu desta inscrição.</p>{:else}<PartList parts={signup.parts} />{/if}
			{#each signup.parts.filter((part) => part.activities !== null) as part (part.code)}
				<p><a class="link" href={activitiesPath(signup.event.code, part.code)}>Ver minhas atividades<span class="visually-hidden">: {part.name}</span></a></p>
			{/each}
			{#if signup.state === 'sent' && me.registration?.state !== 'aprovado' && me.registration?.state !== 'recusado'}
				<p class="note">A inscrição só vale depois que o seu cadastro for aprovado.</p>
			{/if}
			{#if signup.is_open && changes !== null}
				<p class="note">{changes.note}</p>
				<a class="button primary" href={signupPath(signup.event.code)} aria-label="{changes.label}: {signup.event.name}">{changes.label}</a>
			{:else}
				<a class="link" href={signupPath(signup.event.code)}>{signupLinkText(signup)}</a>
			{/if}
		</section>
	{/each}
	{#if me.registration?.state !== 'recusado'}{@render openEvents(notSignedUp(overview.open_events, me.signups), me)}{/if}
	<p class="foot">
		<a class="link" href={PROFILE_PATH}>Ver ou mudar o meu perfil</a>
	</p>
	{@render contact(overview)}
{/snippet}

{#snippet openEvents(events: Overview['open_events'], me: Overview['me'] = null)}
	{#if events.length > 0}
		<h2 class="open">Inscrições abertas</h2>
		<div class="events">
			{#each events as event (event.code)}<EventInvitation {event} step={me === null ? null : eventStep(event, me)} />{/each}
		</div>
	{/if}
{/snippet}

{#snippet contact(overview: Overview)}
	{#if overview.contact !== null}<p class="note">Dúvidas? Escreva para <a href="mailto:{overview.contact}">{overview.contact}</a>.</p>{/if}
{/snippet}

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-3);
		font: 700 32px/40px var(--font-display);
	}
	.lead {
		font-size: 18px;
		line-height: 27px;
	}
	.what {
		display: grid;
		gap: var(--space-2);
		margin: var(--space-3) 0 var(--space-6);
		padding-left: var(--space-6);
	}
	.events {
		display: grid;
		gap: var(--space-4);
	}
	.open {
		margin: var(--space-6) 0 var(--space-3);
		font: 700 24px/28px var(--font-display);
	}
	.actions,
	.next,
	.card {
		margin: var(--space-6) 0;
	}
	.actions .button,
	.next .button {
		width: 100%;
		min-height: 52px;
	}
	.next {
		display: grid;
		gap: var(--space-3);
	}
	.card {
		padding: var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
	}
	.mine {
		margin: var(--space-6) 0 calc(-1 * var(--space-3));
		font: 700 24px/28px var(--font-display);
	}
	.card h2,
	.card h3 {
		margin: 0;
		font: 700 24px/28px var(--font-display);
	}
	.state {
		font: 600 18px/28px var(--font-data);
	}
	.state.good {
		color: var(--ok);
	}
	blockquote {
		margin: var(--space-3) 0 0;
		padding: var(--space-2) var(--space-4);
		border-left: 3px solid var(--warn);
		background: var(--warn-soft);
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	.note {
		margin-top: var(--space-3);
		color: var(--ink-muted);
		font-size: 15px;
	}
	.note a,
	.link {
		color: var(--link);
	}
	.link {
		display: inline-block;
		padding: 10px 0;
	}
	.foot {
		display: flex;
		flex-wrap: wrap;
		gap: 0 var(--space-6);
		margin-top: var(--space-6);
	}
	@media (min-width: 600px) {
		.actions .button,
		.next .button {
			width: auto;
			justify-self: start;
		}
	}
</style>
