<!--
	/voluntarios/cadastro: becoming a volunteer. It is asked once, and approved
	for all years. The data are the profile's: this page asks only for what is
	missing from it, together, and sends it to HR.
-->
<script lang="ts">
	import { site } from '#site';
	import { tick } from 'svelte';
	import type { components } from '#lib/api/app-api.d.ts';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { askBeforeLeaving } from '#lib/screens/perfil/askBeforeLeaving.svelte.ts';
	import { PROFILE_PATH } from '#lib/screens/perfil/cards.ts';
	import MissingFields from '#lib/screens/perfil/components/MissingFields.svelte';
	import PrivacyLine from '#lib/screens/perfil/components/PrivacyLine.svelte';
	import { MissingData } from '#lib/screens/perfil/missingData.svelte.ts';
	import { isRegistrationDone, notSignedUp, signupPath, VOLUNTEER_PATH, type Overview } from '#lib/screens/voluntarios/nextStep.ts';
	import Rules from '#lib/screens/voluntarios/components/Rules.svelte';
	import { RulesReply } from '#lib/screens/voluntarios/rulesReply.svelte.ts';
	import { goWhenUnknown } from '#lib/screens/voluntarios/unknownPerson.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';

	type Registration = components['schemas']['VolunteerRegistration'];
	interface Sent {
		state: string;
		label: string;
		warnings: string[];
	}

	const ADDRESS = '/volunteer/registration';
	const screen = loadScreen<Registration>(() => ADDRESS);
	goWhenUnknown(screen);

	const asked = $derived(screen.data === null ? null : new MissingData(screen.data.cards, screen.data.missing, screen.data.status?.state === 'falta_informacao'));
	const rules = $derived(new RulesReply(screen.data?.rules ?? null, () => session.get<Registration>(ADDRESS)));
	let motivation = $state('');
	let motivationError = $state('');
	let isSending = $state(false);
	let failure = $state('');
	let sent = $state.raw<Sent | null>(null);
	/** The events to sign up for next, once the answer arrives. */
	let nextEvents = $state.raw<Overview['open_events']>([]);
	let box = $state<HTMLElement>();
	askBeforeLeaving(() => sent === null && ((asked?.isDirty ?? false) || motivation.trim() !== ''));

	async function goTo(selector: string) {
		await tick();
		box?.querySelector<HTMLElement>(selector)?.focus();
	}
	const FIRST_WRONG = '[aria-invalid="true"], .message:not(:empty)';
	async function showWrong() {
		await tick();
		const wrong = box?.querySelector<HTMLElement>(FIRST_WRONG);
		// The message of a question is not a field: its first choice is.
		const field = wrong?.matches('.message') ? wrong.closest('fieldset, .field')?.querySelector<HTMLElement>('input, textarea') : wrong;
		field?.focus();
	}

	async function send(event: SubmitEvent, data: Registration) {
		event.preventDefault();
		if (asked === null || isSending) return;
		failure = motivationError = '';
		// Both, so that everything wrong is said at once.
		if (![asked.checkAll(), rules.check()].every(Boolean)) return showWrong();
		isSending = true;
		try {
			const answer = await session.send<Sent>('POST', ADDRESS, { privacy_id: data.privacy.id, cards: asked.body(), motivation: motivation.trim() || null, rules_id: rules.toSend });
			// Asked before showing "Recebemos", so that nothing appears there later.
			const overview = await session.get<Overview>('/volunteer').catch(() => null);
			nextEvents = overview === null ? [] : notSignedUp(overview.open_events, overview.me?.signups ?? []);
			sent = answer;
			scrollTo(0, 0);
			await goTo('h2');
		} catch (cause) {
			if (!(cause instanceof ApiError)) throw cause;
			await refused(cause, asked);
		} finally {
			isSending = false;
		}
	}

	async function refused(cause: ApiError, asked: MissingData) {
		if (cause.code === 'out_of_date') {
			const now = await session.get<Registration>(ADDRESS).catch(() => null);
			if (now !== null && asked.takeNewer(now.cards)) return; // MissingFields asks which one stays
		}
		if ((cause.code === 'not_possible_now' || 'rules' in cause.fields) && (await rules.isOutdated())) return showWrong();
		if (Object.keys(cause.fields).length === 0) {
			failure = cause.message;
			return;
		}
		asked.takeErrors(cause.fields);
		motivationError = cause.fields.motivation ?? '';
		await showWrong();
	}
</script>

<svelte:head><title>Quero ser voluntário - {site.name}</title></svelte:head>

<div class="page" bind:this={box}>
	<h1>Quero ser voluntário</h1>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ser voluntário.">
		{#snippet children(data: Registration)}
			{#if sent !== null}
				<div class="done">
					<h2 tabindex="-1">Recebemos o seu cadastro</h2>
					<p>{sent.state === 'aprovado' ? 'Ele continua aprovado.' : 'Vamos olhar os seus dados. Avisamos por e-mail quando houver resposta.'}</p>
					{#each sent.warnings as warning (warning)}<Notice kind="warn" title={warning} />{/each}
					{#if nextEvents.length > 0}
						<p>
							<strong>Falta a inscrição.</strong> Diga do que quer participar e quando pode.
							{#if sent.state !== 'aprovado'}Você já pode enviar agora; ela só vale depois que o cadastro for aprovado.{/if}
						</p>
					{/if}
					{#if nextEvents.length > 1}
						<!-- They choose there: this page does not say which one is theirs. -->
						<a class="button primary" href={VOLUNTEER_PATH}>Ver as {nextEvents.length} inscrições abertas</a>
					{:else}
						{#if nextEvents.length === 1}<a class="button primary" href={signupPath(nextEvents[0].code)}>Fazer minha inscrição: {nextEvents[0].name}</a>{/if}
						<a class="button" href={VOLUNTEER_PATH}>Voltar para Voluntários</a>
					{/if}
				</div>
			{:else if data.status?.state === 'recusado'}
				<Notice title="O seu cadastro não foi aprovado">
					{#if data.contact !== null}Se tiver dúvidas, escreva para {data.contact}.{/if}
				</Notice>
				<p class="back"><a class="button" href={VOLUNTEER_PATH}>Voltar para Voluntários</a></p>
			{:else if isRegistrationDone(data.status) && data.missing.length === 0}
				<div class="done">
					<h2>Não falta nada</h2>
					<p>{data.status?.state === 'aprovado' ? 'O seu cadastro está aprovado, e vale para todos os anos.' : 'Já recebemos o seu cadastro. Avisamos por e-mail quando houver resposta.'}</p>
					<a class="button" href={PROFILE_PATH}>Ver ou mudar os meus dados</a>
					<a class="button" href={VOLUNTEER_PATH}>Voltar para Voluntários</a>
				</div>
			{:else if asked !== null}
				{#if data.status?.state === 'falta_informacao' && data.status.message !== null}
					<div class="asked"><Notice kind="warn" title="O que falta">{data.status.message}</Notice></div>
				{:else if data.missing.length === 0}
					<p>Já temos tudo de que precisamos. Falta só você enviar.</p>
				{:else}
					<p>Pedimos só o que ainda não temos. Você responde uma vez, e vale para todos os anos.</p>
				{/if}
				<form novalidate onsubmit={(event) => send(event, data)}>
					<MissingFields {asked} privacy={data.privacy} />
					{#if data.asks_motivation}
						<div class="field motivation">
							<label for="motivation">Por que você quer participar?&nbsp;<span class="optional">(opcional)</span></label>
							<textarea id="motivation" class="input" rows="3" maxlength="1000" aria-describedby="motivation-message" aria-invalid={motivationError !== ''} bind:value={motivation}></textarea>
							<p id="motivation-message" class="message" role="status">{motivationError}</p>
						</div>
					{/if}
					<Rules reply={rules} />
					<PrivacyLine privacy={data.privacy} action="enviar" />
					<p class="failure" role="alert">{failure}</p>
					<button type="submit" class="button primary" disabled={isSending}>Enviar meu cadastro</button>
				</form>
			{/if}
		{/snippet}
	</LoadedPage>
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-3);
		font: 700 28px/32px var(--font-display);
	}
	h2 {
		font: 700 26px/32px var(--font-display);
	}
	h2:focus {
		outline: none;
	}
	.done {
		display: grid;
		gap: var(--space-4);
	}
	.asked,
	.back {
		margin: var(--space-3) 0;
	}
	.asked :global(p) {
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	.motivation {
		margin-top: var(--space-6);
	}
	label {
		display: block;
		margin-bottom: var(--space-1);
		font: 600 16px/24px var(--font-data);
	}
	.optional {
		color: var(--ink-muted);
		font-weight: 500;
	}
	.message,
	.failure {
		min-height: 24px;
		color: var(--danger);
		font-size: 15px;
		line-height: 20px;
	}
	form .button {
		width: 100%;
		min-height: 52px;
	}
	@media (min-width: 600px) {
		form .button {
			width: auto;
		}
	}
</style>
