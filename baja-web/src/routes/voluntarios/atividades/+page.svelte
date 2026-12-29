<!--
	/voluntarios/atividades?evento=...&parte=...: what somebody with a place
	does at the event, on which days, and their answer.

	They answer what they read. If HR sent something newer meanwhile, the
	answer is refused, and the page shows the new one and says so.
-->
<script lang="ts">
	import { site } from '#site';
	import { tick } from 'svelte';
	import { browser } from '$app/env';
	import { goto } from '$app/navigation';
	import { page } from '$app/state';
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import { answerText, changeText, daysToAnswer, guidanceOf, titleOf, type Activities } from '#lib/screens/voluntarios/activities.ts';
	import CannotDialog from '#lib/screens/voluntarios/components/CannotDialog.svelte';
	import DayCard from '#lib/screens/voluntarios/components/DayCard.svelte';
	import GuidanceList from '#lib/screens/voluntarios/components/GuidanceList.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { signupPath, VOLUNTEER_PATH } from '#lib/screens/voluntarios/nextStep.ts';
	import { goWhenUnknown } from '#lib/screens/voluntarios/unknownPerson.svelte.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';

	const codeOf = (name: string) => (browser ? page.url.searchParams.get(name) : null);
	const [event, part] = $derived([codeOf('evento'), codeOf('parte')]);
	const query = $derived(event === null || part === null ? null : `?event=${encodeURIComponent(event)}&part=${encodeURIComponent(part)}`);
	$effect(() => {
		if (query === null) void goto(VOLUNTEER_PATH, { replaceState: true });
	});
	const screen = loadScreen<Activities>(() => (query === null ? null : `/volunteer/signup/activities${query}`));
	goWhenUnknown(screen);

	let heading = $state<HTMLElement>();
	let status = $state<HTMLElement>();
	let open = $state<'cannot' | 'leave' | null>(null);
	let isConfirming = $state(false);
	let error = $state('');
	/** Something newer arrived while they were answering. Said until they leave the page: taking it away would pull everything up. */
	let wasOutdated = $state(false);
	// What they typed in "Não posso", also after closing it.
	let chosen = $state<string[]>([]);
	let comment = $state('');

	/** Sends an answer to what is on the screen. False: there is something newer, which they have to read first. Throws when it failed. */
	async function answer(kind: 'confirm' | 'cannot', body: { days?: string[]; comment: string | null }): Promise<boolean> {
		const data = screen.data;
		if (data === null) return false;
		try {
			screen.data = await session.send<Activities>('POST', `/volunteer/signup/activities/${kind}${query}`, { number: data.number, ...body });
			return true;
		} catch (cause) {
			if (!(cause instanceof ApiError) || cause.code !== 'out_of_date') throw cause;
			const newer = await session.get<Activities>(`/volunteer/signup/activities${query}`);
			const days = daysToAnswer(newer);
			chosen = chosen.filter((day) => days.includes(day));
			screen.data = newer;
			wasOutdated = true;
			await tick();
			scrollTo(0, 0);
			heading?.focus({ preventScroll: true });
			return false;
		}
	}

	async function confirm() {
		if (isConfirming) return;
		isConfirming = true;
		error = '';
		try {
			const wasTaken = await answer('confirm', { comment: null });
			// The button is gone: whoever uses the keyboard or a screen reader goes on from the answer.
			if (wasTaken) status?.focus({ preventScroll: true });
		} catch (cause) {
			error = cause instanceof ApiError ? cause.message : 'Não deu certo. Tente de novo em instantes.';
		} finally {
			isConfirming = false;
		}
	}

	async function cannot() {
		error = '';
		await answer('cannot', { days: chosen, comment: comment.trim() === '' ? null : comment });
	}

	async function leave(data: Activities) {
		await session.send('POST', `/volunteer/signup/withdraw?event=${encodeURIComponent(data.event.code)}`, { part: data.part.code });
		await goto(signupPath(data.event.code));
	}
</script>

<svelte:head><title>Minhas atividades - {site.name}</title></svelte:head>

<div class="page">
	<h1>Minhas atividades</h1>
	<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para ver as suas atividades.">
		{#snippet children(data: Activities)}
			{@const guidance = guidanceOf(data.days)}
			<!-- Something newer is another page: nothing of the old one slides to a new place. -->
			{#key data.number}
				<h2 bind:this={heading} tabindex="-1">{data.event.name}</h2>
				<p class="about">{data.part.name}. Enviado em {momentLabel(data.sent_at)}.</p>
				{#if wasOutdated}<Notice kind="warn" title="As suas atividades mudaram enquanto você lia">Por isso a resposta que você deu à versão anterior não valeu. Esta é a nova.</Notice>{/if}

				{#if data.message !== null}
					<section>
						<h3>Recado do RH</h3>
						<blockquote>{data.message}</blockquote>
					</section>
				{/if}

				{#if data.changes.length > 0}
					<section>
						<h3>O que mudou</h3>
						<ul class="changes">
							{#each data.changes as change (change.day)}
								{@const text = changeText(change)}
								<li>
									<strong>{titleOf(change.day)}</strong>
									{#if text.before !== null}<p class="before">Antes: {text.before}</p>{/if}
									<p>Agora: {text.now}</p>
								</li>
							{/each}
						</ul>
					</section>
				{/if}

				<section>
					<h3>O que você faz</h3>
					{#if data.days.length === 0}
						<p>Você não tem nenhuma atividade por enquanto. Se isso mudar, avisamos por e-mail.</p>
					{:else}
						<div class="days">{#each data.days as day (day.day)}<DayCard {day} />{/each}</div>
					{/if}
				</section>

				{#if guidance.length > 0}
					<section>
						<h3>Grupos de WhatsApp e recados</h3>
						<GuidanceList {guidance} />
					</section>
				{/if}

				{#if data.earlier_messages.length > 0}
					<section>
						<h3>Recados anteriores do RH</h3>
						{#each data.earlier_messages as { sent_at, message } (sent_at)}
							<p class="about">{momentLabel(sent_at)}</p>
							<blockquote>{message}</blockquote>
						{/each}
					</section>
				{/if}

				<!-- Everything that changes with an answer is in places of a fixed height, or at the end of the page. -->
				<section>
					<h3>A sua resposta</h3>
					<p class="status" class:good={data.answer?.kind === 'confirmed'} bind:this={status} tabindex="-1" role="status">
						{answerText(data)}
						{#if data.may_answer && data.answer === null && data.part.state === 'selecionado'}Ao confirmar, você também confirma a sua vaga.{/if}
					</p>
					<div class="buttons">
						{#if data.may_answer}
							<!-- aria-disabled, and not disabled: the button keeps the focus while it works. -->
							{#if data.answer?.kind !== 'confirmed'}<button type="button" class="button primary" aria-disabled={isConfirming} onclick={confirm}>{data.answer === null ? 'Confirmar' : 'Agora eu posso: confirmar'}</button>{:else}<span class="taken" aria-hidden="true">✓ Confirmado</span>{/if}
							<button type="button" class="button" aria-disabled={isConfirming} onclick={() => !isConfirming && (open = 'cannot')}>{data.answer?.kind === 'cannot' ? 'Mudar o que avisei' : daysToAnswer(data).length > 0 ? 'Não posso em algum dia' : 'Não vou conseguir'}</button>
						{/if}
					</div>
					<p class="error" role="alert">{error}</p>
					{#if data.may_answer}<button type="button" class="as-link" onclick={() => (open = 'leave')}>Não vou poder ir ao evento</button>{/if}
					<p><a class="link" href={signupPath(data.event.code)}>Ver minha inscrição</a></p>
				</section>

				{#if data.answer?.kind === 'cannot'}
					<section>
						<h3>O que você avisou</h3>
						{#if data.answer.days.length > 0}<p>Não pode em: {data.answer.days.map(titleOf).join('; ')}.</p>{/if}
						{#if data.answer.comment !== null}<blockquote>{data.answer.comment}</blockquote>{/if}
						<p class="about">Enviado em {momentLabel(data.answer.at)}.</p>
					</section>
				{/if}
			{/key}

			{#if open === 'cannot'}
				<CannotDialog days={daysToAnswer(data)} bind:chosen bind:comment send={cannot} onclose={() => (open = null)} />
			{:else if open === 'leave'}
				<ConfirmDialog title="Não vai poder participar de {data.part.name}?" confirmLabel="Não vou poder ir" confirm={() => leave(data)} onclose={() => (open = null)}>
					<p>A sua vaga fica livre para outra pessoa. Se for só em algum dia, feche e use “Não posso em algum dia”.</p>
				</ConfirmDialog>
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
		color: var(--ink-muted);
		font: 600 18px/24px var(--font-data);
	}
	h2 {
		margin-bottom: var(--space-1);
		font: 700 26px/32px var(--font-display);
	}
	h2:focus,
	.status:focus {
		outline: none;
	}
	h3 {
		margin: 0 0 var(--space-2);
		font: 600 18px/24px var(--font-data);
	}
	section {
		margin-top: var(--space-6);
	}
	.about,
	.before {
		color: var(--ink-muted);
	}
	blockquote {
		margin: 0;
		padding: var(--space-2) var(--space-4);
		border-left: 3px solid var(--link);
		background: var(--info-soft);
		white-space: pre-line;
		overflow-wrap: anywhere;
	}
	.changes {
		display: grid;
		gap: var(--space-3);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.changes strong {
		display: inline-block;
		font: 600 16px/24px var(--font-data);
	}
	.changes strong::first-letter {
		text-transform: uppercase;
	}
	.days {
		display: grid;
		gap: var(--space-3);
	}
	.status {
		min-height: 96px;
	}
	.status.good {
		color: var(--ok);
	}
	/* Two places of a fixed size: when one button changes or goes, the other stays where it is. */
	.buttons {
		display: grid;
		grid-auto-rows: 44px;
		gap: var(--space-3);
		min-height: calc(2 * 44px + var(--space-3));
	}
	.taken {
		align-self: center;
		color: var(--ok);
		font: 600 16px/24px var(--font-data);
		text-align: center;
	}
	.error {
		min-height: 48px;
		padding-top: var(--space-2);
		color: var(--danger);
		font-size: 15px;
	}
	.link {
		display: inline-block;
		padding: 10px 0;
		color: var(--link);
	}
	@media (min-width: 600px) {
		.status {
			min-height: 48px;
		}
		.buttons {
			grid-template-columns: repeat(2, 250px);
			min-height: 44px;
		}
	}
</style>
