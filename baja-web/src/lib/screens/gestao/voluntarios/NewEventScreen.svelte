<!--
	A new event from a previous one. Everything is filled in from last time, and
	the dates follow the first day of the competition. Nothing is created before
	the button at the end.
-->
<script lang="ts">
	import { goto } from '$app/navigation';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import { dayLabel, dayRange } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import DateLine from './components/DateLine.svelte';
	import { EventCopy } from './eventCopy.svelte.ts';
	import type { CampaignToCopy, EventToCopy } from './eventCopy.ts';
	import { counted } from './rounds.ts';
	import { setupAddress, type SetupEvent } from './setup.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, event }: { program: ManagedProgram; event: SetupEvent } = $props();
	const screen = loadScreen<EventToCopy>(() => `${API}/setup/copy?prog=${program.id}&event=${event.id}`);
	const today = new Date().toISOString().slice(0, 10);
	const copy = $derived(screen.data === null ? null : new EventCopy(screen.data, today));

	let isBusy = $state(false);
	let error = $state('');
	/** Created, and something could not come along. */
	let done = $state.raw<{ event: number; warnings: string[] } | null>(null);

	async function create(now: EventCopy) {
		error = now.problem;
		if (error !== '') return;
		isBusy = true;
		try {
			const answer = await session.send<{ event: number; warnings: string[] }>('POST', `${API}/setup/copy?prog=${program.id}`, now.request());
			if (answer.warnings.length === 0) await goto(setupAddress(program.id, answer.event));
			else {
				done = answer;
				window.scrollTo({ top: 0 });
			}
		} catch (cause) {
			error = cause instanceof ApiError ? Object.values(cause.fields).join(' ') || cause.message : 'Não deu certo. Tente de novo em instantes.';
		} finally {
			isBusy = false;
		}
	}

	/** "51 atividades, 7 itens, as regras da seleção (em rascunho) e 8 e-mails" */
	function comesWith({ rounds, emails }: CampaignToCopy): string {
		const activities = rounds.reduce((sum, round) => sum + round.activities, 0);
		const items = rounds.reduce((sum, round) => sum + round.items.length, 0);
		const parts = [
			'o formulário', counted(activities, 'atividade', 'atividades'), counted(items, 'item pedido depois da seleção', 'itens pedidos depois da seleção'),
			...(rounds.some(({ has_rules }) => has_rules) ? ['as regras da seleção, em rascunho'] : []), ...(emails > 0 ? [counted(emails, 'e-mail próprio', 'e-mails próprios')] : [])
		];
		return `Vêm ${parts.slice(0, -1).join(', ')} e ${parts.at(-1)}.`;
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#if done !== null}
		<Notice kind="warn" title="O evento foi criado, em rascunho. Nem tudo veio:">Anote o que falta refazer.</Notice>
		<ul class="warnings">
			{#each done.warnings as warning (warning)}<li>{warning}</li>{/each}
		</ul>
		<a class="button primary" href={setupAddress(program.id, done.event)}>Preparar o evento novo</a>
	{:else if copy !== null}
		{@render form(copy)}
	{/if}
</LoadedPage>

{#snippet form(now: EventCopy)}
	<form
		novalidate
		onsubmit={(submit) => {
			submit.preventDefault();
			void create(now);
		}}
	>
		<div class="fields">
			<label><span>Nome do evento novo</span><input class="input" maxlength="120" bind:value={now.name} /></label>
			<label>
				<span>Primeiro dia da competição</span>
				<input class="input" type="date" bind:value={now.first} />
				<span class="muted">{now.first === '' ? 'Escolha o dia' : dayLabel(now.first)}. As outras datas andam junto.</span>
			</label>
		</div>

		{#each now.source.campaigns as campaign (campaign.id)}
			<section>
				<label class="choice"><input type="checkbox" checked={now.comes(campaign)} onchange={(change) => now.choose(campaign, change.currentTarget.checked)} /> <strong>{campaign.name}</strong></label>
				{#if now.comes(campaign)}
					<p class="muted">{comesWith(campaign)}</p>
					<label class="name"><span>Nome novo desta inscrição</span><input class="input" maxlength="120" value={now.nameOf(campaign)} oninput={(input) => now.rename(campaign, input.currentTarget.value)} /></label>
					<h3>Inscrições</h3>
					<DateLine label="Abrem" kind="datetime-local" before={campaign.opens_at} value={now.date(`opens:${campaign.id}`, campaign.opens_at)} onchange={(typed) => now.setDate(`opens:${campaign.id}`, typed)} />
					<DateLine label="Fecham" kind="datetime-local" before={campaign.closes_at} value={now.date(`closes:${campaign.id}`, campaign.closes_at)} onchange={(typed) => now.setDate(`closes:${campaign.id}`, typed)} />
					{#each campaign.rounds as round (round.id)}
						<h3>{round.name} <span class="muted">{dayRange(round.from, round.to)}</span></h3>
						<DateLine label="Primeiro dia" before={round.from} value={now.date(`from:${round.id}`, round.from)} onchange={(typed) => now.setDate(`from:${round.id}`, typed)} />
						<DateLine label="Último dia" before={round.to} value={now.date(`to:${round.id}`, round.to)} onchange={(typed) => now.setDate(`to:${round.id}`, typed)} />
						{#each round.items as item (item.id)}
							<DateLine label="Prazo: {item.name}" before={item.deadline} value={now.date(`deadline:${item.id}`, item.deadline).slice(0, 10)} onchange={(typed) => now.setDate(`deadline:${item.id}`, typed)} />
						{/each}
					{/each}
				{/if}
			</section>
		{/each}

		<section>
			<label class="choice"><input type="checkbox" bind:checked={now.withDemand} /> <strong>Trazer também a demanda</strong></label>
			<p class="muted">
				{#if now.demand.lines === 0}O evento anterior não tem linhas abertas na demanda.{:else}{counted(now.demand.lines, 'linha', 'linhas')}, {counted(now.demand.places, 'lugar', 'lugares')}. Cada linha vai para o mesmo dia do evento novo: o segundo dia continua no segundo dia.{/if}
			</p>
		</section>

		<p class="people"><strong>Nada sobre pessoas vem:</strong> nem inscrições, líderes, pedidos de chefes, seleção, alocação ou links do WhatsApp.</p>
		<!-- Always the same height, so that a message does not push the button. -->
		<p class="error" role="alert">{error}</p>
		<button type="submit" class="button primary" disabled={isBusy}>{isBusy ? 'Criando…' : 'Criar em rascunho'}</button>
		<p class="muted">Ninguém vê o evento novo até as inscrições serem abertas.</p>
	</form>
{/snippet}

<style>
	form,
	.warnings {
		max-width: 760px;
	}
	.fields {
		display: grid;
		gap: var(--space-4);
		margin-bottom: var(--space-6);
	}
	@media (min-width: 700px) {
		.fields {
			grid-template-columns: 1fr 1fr;
		}
	}
	label:not(.choice) {
		display: grid;
		align-content: start;
		gap: var(--space-1);
	}
	section {
		padding: var(--space-4) 0;
		border-top: 1px solid var(--line-strong);
	}
	section > .muted,
	.name {
		margin-top: var(--space-3);
	}
	h3 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 16px/24px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	.people {
		padding: var(--space-3) var(--space-4);
		border-radius: var(--radius-control);
		background: var(--info-soft);
	}
	.error {
		min-height: 48px;
		margin: var(--space-3) 0;
		color: var(--danger);
	}
	button + .muted {
		margin-top: var(--space-2);
	}
	.warnings {
		margin: var(--space-4) 0 var(--space-6);
		padding-left: var(--space-6);
	}
</style>
