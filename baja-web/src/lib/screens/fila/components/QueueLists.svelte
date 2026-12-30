<!--
	Filas: the queues that are open now or will open, for everybody; and, for
	who is logged in, theirs: the cars they take numbers for and the queues
	they manage.
-->
<script lang="ts">
	import { page } from '$app/state';
	import type { QueuesAnswer } from '#lib/api/appClient.ts';
	import { ApiError, fetchQueueList } from '#lib/api/client.ts';
	import type { Queue } from '#lib/api/types.ts';
	import Notice from '#lib/components/Notice.svelte';
	import Plate from '#lib/screens/resultados/components/Plate.svelte';
	import { loginAddress } from '#lib/session/loginTrip.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { managerAddress, publicAddress, settingsAddress, teamAddress } from '../place.ts';
	import { openingText } from '../texts.ts';

	let { evt }: { /** Only the queues of this event, also the closed ones. */ evt: string | null } = $props();

	let queues = $state.raw<Queue[] | null>(null);
	let mine = $state.raw<QueuesAnswer | null>(null);
	let error = $state.raw<string | null>(null);
	let attempt = $state(0);
	/** For "opens at 8:00" or "opens on 31/03"; the exact time does not matter here. */
	const now = $derived(queues === null ? 0 : Date.now());

	const messageOf = (cause: unknown) => (cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.');

	$effect(() => {
		void attempt;
		const cancel = new AbortController();
		fetchQueueList(evt, cancel.signal)
			.then((answer) => (queues = answer.queues))
			.catch((cause) => {
				if (cancel.signal.aborted) return;
				error = cause instanceof ApiError && cause.httpStatus === 404 ? 'Este evento não existe. Confira o endereço.' : messageOf(cause);
			});
		return () => cancel.abort();
	});

	const mayAsk = $derived(session.status === 'loggedIn');
	$effect(() => {
		void attempt;
		if (!mayAsk) return;
		const cancel = new AbortController();
		session
			.get<QueuesAnswer>('/queues', cancel.signal)
			.then((answer) => (mine = answer))
			.catch((cause) => {
				if (!cancel.signal.aborted) error = messageOf(cause);
			});
		return () => cancel.abort();
	});

	/** Until both answers are there: the person's own queues come first, and would push the others down. */
	const isLoading = $derived(error === null && (queues === null || session.status === 'loading' || (mayAsk && mine === null)));
	const place = (queue: Queue) => ({ evt: queue.event.id, id: queue.id });

	function tryAgain() {
		error = null;
		attempt++;
	}
</script>

{#snippet entry(queue: Queue, address: string, car: number | null = null, team = '')}
	<li>
		<a href={address}>
			{#if car !== null}<Plate carNumber={car} />{/if}
			<span class="text">
				<strong>{queue.name}{team === '' ? '' : ` · ${team}`}</strong>
				<span class="about"><span class:open={queue.open}>{openingText(queue, now)}</span> · {queue.event.title}{queue.event.test ? ' (teste)' : ''}</span>
			</span>
		</a>
	</li>
{/snippet}

<h1>Filas</h1>
{#if isLoading}
	<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 240px"></span></div>
{:else}
	{#if error !== null}
		<Notice kind="danger" title="Não foi possível carregar tudo">{error}</Notice>
		<button type="button" class="button" onclick={tryAgain}>Tentar de novo</button>
	{/if}
	{#if mine !== null && mine.teams.length > 0}
		<h2>Senhas da sua equipe</h2>
		<ul>
			{#each mine.teams as { queue, car, team } (`${queue.event.id}/${queue.id}/${car}`)}
				{@render entry(queue, teamAddress(place(queue), car), car, team)}
			{/each}
		</ul>
	{/if}
	{#if mine !== null && mine.managed.length > 0}
		<h2>Filas que você gerencia</h2>
		<ul>
			{#each mine.managed as queue (`${queue.event.id}/${queue.id}`)}{@render entry(queue, managerAddress(place(queue)))}{/each}
		</ul>
	{/if}
	{#if mine !== null && mine.configurable_events.length > 0}
		<h2>Configurar filas</h2>
		<ul>
			{#each mine.configurable_events as event (event.id)}
				<li><a href={settingsAddress(event.id)}><strong>{event.title}{event.test ? ' (teste)' : ''}</strong></a></li>
			{/each}
		</ul>
	{/if}
	{#if queues !== null}
		<h2>{evt === null ? 'Filas abertas' : `Filas de ${queues[0]?.event.title ?? evt}`}</h2>
		<ul>
			{#each queues as queue (`${queue.event.id}/${queue.id}`)}{@render entry(queue, publicAddress(place(queue)))}{/each}
		</ul>
		{#if queues.length === 0}<p>{evt === null ? 'Nenhuma fila está aberta agora.' : 'Este evento não tem filas.'}</p>{/if}
	{/if}
	{#if session.status === 'loggedOut'}
		<p class="login">Sua equipe tira senha pelo app? <a href={loginAddress(page.url.pathname + page.url.search)}>Entre</a> para ver as suas filas.</p>
	{/if}
{/if}

<style>
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 18px/24px var(--font-data);
	}
	ul {
		display: grid;
		gap: var(--space-2);
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li a {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 64px;
		padding: var(--space-2) var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		text-decoration: none;
	}
	li a:hover {
		border-color: var(--action);
	}
	.text {
		display: grid;
		min-width: 0;
	}
	strong {
		overflow: hidden;
		text-overflow: ellipsis;
		font: 600 17px/24px var(--font-data);
	}
	.about {
		color: var(--ink-muted);
		font: 500 14px/20px var(--font-data);
	}
	.open {
		color: var(--ok);
	}
	.login {
		margin-top: var(--space-8);
		color: var(--ink-muted);
	}
	.login a {
		color: var(--link);
	}
	.button {
		margin-top: var(--space-3);
	}
</style>
