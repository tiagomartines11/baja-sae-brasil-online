<!--
	"Notificações": turning them on in this device, and choosing what to follow.
	Nobody needs a login. What the page shows as on or followed is what the
	server has stored, never what was just pressed.
-->
<script lang="ts">
	import { onMount, untrack } from 'svelte';
	import type { NotificationsAnswer, NotificationTeam } from '#lib/api/appClient.ts';
	import { ApiError } from '#lib/api/client.ts';
	import Notice from '#lib/components/Notice.svelte';
	import PickerSheet from '#lib/components/PickerSheet.svelte';
	import HomeScreenSteps from './HomeScreenSteps.svelte';
	import { loadNotifications } from './notificationsApi.ts';
	import { needsHomeScreen, readBrowserFacts, unblockSteps } from './platform.ts';
	import { findTeams, followedFirst } from './teams.ts';
	import { sentenceFor, ThisDevice } from './thisDevice.svelte.ts';

	let {
		evt,
		fromOldAddress
	}: {
		evt: string | null;
		/** They came by the address of the notifications we had before. */
		fromOldAddress: boolean;
	} = $props();

	const facts = readBrowserFacts();
	const device = new ThisDevice();

	let answer = $state.raw<NotificationsAnswer | null>(null);
	let error = $state.raw<ApiError | null>(null);
	let attempt = $state(0);
	/** In the order of when the page opened: pressing a team does not move it. */
	let teams = $state.raw<NotificationTeam[]>([]);

	$effect(() => {
		void attempt;
		const cancel = new AbortController();
		error = null;
		loadNotifications(evt, cancel.signal)
			.then(async (loaded) => {
				// Another event chosen: the device was already asked about.
				if (untrack(() => device.status) === 'loading' || untrack(() => device.status) === 'unavailable') await device.check(loaded.public_key);
				if (cancel.signal.aborted) return;
				teams = followedFirst(loaded.teams, ({ number }) => loaded.event !== null && device.follows(loaded.event.id, number));
				answer = loaded;
			})
			.catch((cause) => {
				if (!cancel.signal.aborted) error = cause instanceof ApiError ? cause : new ApiError('Não foi possível abrir as notificações.', 0, null);
			});
		return () => cancel.abort();
	});

	// The person went to the browser's settings and came back by "back".
	onMount(() => {
		const recheck = (event: PageTransitionEvent) => event.persisted && answer !== null && void device.check(answer.public_key);
		addEventListener('pageshow', recheck);
		return () => removeEventListener('pageshow', recheck);
	});

	// ---- What the person does -------------------------------------------------

	/** Which thing is being done now: a button's name, or a team. Null when nothing is. */
	let doing = $state<string | null>(null);
	let said = $state.raw<{ kind: 'info' | 'danger'; text: string; where: 'device' | 'follow' } | null>(null);

	async function act(name: string, where: 'device' | 'follow', work: () => Promise<void>, done = '') {
		if (doing !== null) return;
		doing = name;
		said = null;
		try {
			await work();
			if (done !== '') said = { kind: 'info', text: done, where };
		} catch (cause) {
			said = { kind: 'danger', text: sentenceFor(cause), where };
		} finally {
			doing = null;
		}
	}

	/** The mark in the box changes when the server confirms, not when it is pressed. */
	function toggle(event: Event & { currentTarget: HTMLInputElement }, eventId: string, team: number | null) {
		const box = event.currentTarget;
		const wanted = box.checked;
		box.checked = !wanted;
		void act(team === null ? 'general' : `team-${team}`, 'follow', async () => {
			await device.follow(eventId, team, wanted);
			box.checked = device.follows(eventId, team);
		});
	}

	let typed = $state('');
	const found = $derived(findTeams(teams, typed));
</script>

{#snippet status(where: 'device' | 'follow')}
	<p class="said {said?.where === where ? said.kind : ''}" role="status">{said?.where === where ? said.text : ''}</p>
{/snippet}

{#snippet choice(label: string, help: string, eventId: string, team: number | null, name: string)}
	<label class="choice" aria-busy={doing === name}>
		<input type="checkbox" checked={device.follows(eventId, team)} onchange={(event) => toggle(event, eventId, team)} />
		<span><strong>{label}</strong><small>{help}</small></span>
		<span class="wait" aria-hidden="true">{doing === name ? 'Salvando' : ''}</span>
	</label>
{/snippet}

<h1>Notificações</h1>

{#if error !== null}
	<Notice kind="danger" title="Não foi possível abrir as notificações">{error.message}</Notice>
	<button type="button" class="button retry" onclick={() => attempt++}>Tentar de novo</button>
{:else if answer === null}
	<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 280px"></span></div>
{:else}
	{@const { public_key: publicKey, event, events } = answer}
	{#if fromOldAddress && device.status !== 'on'}
		<div class="old"><Notice kind="warn" title="As notificações mudaram">As antigas não chegam mais. Ligue de novo aqui e escolha o que quer seguir.</Notice></div>
	{/if}

	<section aria-labelledby="device">
		<h2 id="device">Neste aparelho</h2>
		{#if device.status !== 'on' && needsHomeScreen(facts)}
			<Notice title="No iPhone e no iPad, é preciso um ícone">A Apple só deixa receber notificações de um site aberto pela Tela de Início.</Notice>
			<HomeScreenSteps />
		{:else if device.status === 'unsupported'}
			<Notice kind="warn" title="Este navegador não recebe notificações">Abra esta página no Chrome, no Firefox, no Edge ou no Safari, fora de uma janela anônima.</Notice>
		{:else if device.status === 'blocked'}
			<Notice kind="warn" title="As notificações estão bloqueadas neste navegador">Só você pode liberar, nas configurações:</Notice>
			<ol>
				{#each unblockSteps(facts) as step (step)}<li>{step}</li>{/each}
			</ol>
			<button type="button" class="button" onclick={() => act('check', 'device', () => device.check(publicKey))}>Já liberei</button>
		{:else if publicKey === null}
			<Notice kind="warn" title="As notificações não estão disponíveis agora">Tente de novo mais tarde.</Notice>
		{:else if device.status === 'unavailable'}
			<Notice kind="danger" title="Não foi possível saber se estão ligadas">Verifique sua internet e tente de novo.</Notice>
			<button type="button" class="button retry" onclick={() => act('check', 'device', () => device.check(publicKey))}>Tentar de novo</button>
		{:else if device.status === 'on'}
			<p class="state on">Ligadas</p>
			<div class="buttons">
				<button type="button" class="button" aria-disabled={doing !== null} onclick={() => act('off', 'device', () => device.turnOff(), 'Desligadas. Nada mais chega neste aparelho.')}>Desligar</button>
				<button
					type="button"
					class="button"
					aria-disabled={doing !== null}
					onclick={() => act('test', 'device', () => device.sendTest(), 'Teste pedido. Ele chega em alguns segundos.')}
				>
					Enviar um teste para mim
				</button>
			</div>
			<!-- Always there, and not in the message: that one has room for two lines, and would push what is under it. -->
			<p class="help">Se o teste não chegar, veja se o aparelho está no modo silencioso ou Não Perturbe.</p>
			{#if device.stored?.receives_for_real === false}
				<p class="help">Este é um site de testes: as notificações não são enviadas de verdade a este aparelho.</p>
			{/if}
		{:else}
			<p class="state">Desligadas</p>
			<p class="help">Receba as pontuações e as chamadas da fila das equipes que você escolher, e os avisos do evento.</p>
			<div class="buttons">
				<button type="button" class="button primary" aria-disabled={doing !== null} onclick={() => act('on', 'device', () => device.turnOn(publicKey, event?.id ?? null))}>Ligar as notificações</button>
			</div>
		{/if}
		{@render status('device')}
	</section>

	{#if device.status === 'on'}
		<section aria-labelledby="follow">
			<h2 id="follow">O que você segue</h2>
			{#if event === null}
				<p class="help">Nenhum evento para seguir agora. Quando houver um, ele aparece aqui.</p>
			{:else}
				{#if events.length > 1}
					<PickerSheet
						name="event"
						label="Evento"
						selectedLabel={event.title}
						groups={[{ title: null, entries: events.map(({ id, title }) => ({ value: id, label: title })) }]}
						selectedValue={event.id}
						addressFor={(id) => `?evt=${id}`}
					/>
				{:else}
					<p class="event">{event.title}</p>
				{/if}
				{@render status('follow')}
				{#key event.id}
					{@render choice('Avisos gerais do evento', 'Recados da organização para todos.', event.id, null, 'general')}
					{#if teams.length > 0}
						<h3>Equipes</h3>
						<p class="help">Pontuações publicadas e chamadas da fila.</p>
						<input type="search" aria-label="Buscar equipe" placeholder="Buscar número, equipe ou escola" autocomplete="off" bind:value={typed} />
						<ul>
							{#each found as team (team.number)}
								<li>{@render choice(`${team.number} · ${team.name}`, team.school, event.id, team.number, `team-${team.number}`)}</li>
							{/each}
						</ul>
						{#if found.length === 0}<p class="help">Nenhuma equipe com “{typed}”.</p>{/if}
					{:else}
						<p class="help">As equipes deste evento ainda não foram publicadas.</p>
					{/if}
				{/key}
			{/if}
		</section>
	{/if}

	{#if !needsHomeScreen(facts)}
		<details>
			<summary>Como ligar em um iPhone ou iPad</summary>
			<HomeScreenSteps />
		</details>
	{/if}
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		margin-bottom: var(--space-2);
		font: 600 20px/28px var(--font-data);
	}
	h3 {
		margin: var(--space-4) 0 0;
		font: 600 18px/24px var(--font-data);
	}
	section {
		margin-bottom: var(--space-4);
		padding: var(--space-4);
		border-radius: var(--radius-panel);
		background: var(--surface);
	}
	.old {
		margin-bottom: var(--space-4);
	}
	ol {
		display: grid;
		gap: var(--space-2);
		margin: var(--space-3) 0;
		padding-left: var(--space-6);
	}
	.state {
		font: 600 24px/32px var(--font-data);
	}
	.state.on {
		color: var(--ok);
	}
	.event {
		font: 600 17px/24px var(--font-data);
	}
	.help {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
	}
	.buttons + .help {
		margin-top: var(--space-3);
	}
	.buttons {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-2);
		margin-top: var(--space-3);
	}
	.buttons .button {
		min-height: var(--size-touch);
	}
	[aria-disabled='true'] {
		opacity: 0.6;
		cursor: default;
	}
	.retry {
		margin-top: var(--space-4);
	}
	.said {
		min-height: 48px;
		align-content: center;
		font: 600 15px/22px var(--font-data);
	}
	.said.danger {
		color: var(--danger);
	}
	.said.info {
		color: var(--ok);
	}
	input[type='search'] {
		width: 100%;
		height: var(--size-touch);
		margin: var(--space-3) 0;
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li + li .choice {
		border-top: 1px solid var(--line);
	}
	.choice {
		display: flex;
		gap: var(--space-3);
		min-height: 56px;
		padding: var(--space-2) 0;
		cursor: pointer;
	}
	.choice input {
		flex: none;
		width: 24px;
		height: 24px;
		margin: 0;
		accent-color: var(--action);
	}
	.choice > span:first-of-type {
		flex: 1;
		min-width: 0;
		overflow-wrap: anywhere;
	}
	.choice strong {
		display: block;
		font: 600 16px/24px var(--font-data);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
	.wait {
		flex: none;
		width: 64px;
		color: var(--ink-muted);
		font-size: 14px;
		text-align: right;
	}
	summary {
		min-height: var(--size-touch);
		align-content: center;
		color: var(--link);
		font: 600 16px/24px var(--font-data);
		cursor: pointer;
	}
</style>
