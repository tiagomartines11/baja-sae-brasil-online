<!-- One prova, for one person: the list of cars, one car, or the rolling form. -->
<script lang="ts">
	import { site } from '#site';
	import { onMount, untrack } from 'svelte';
	import { goto } from '$app/navigation';
	import EventEnded from '#lib/components/EventEnded.svelte';
	import Notice from '#lib/components/Notice.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import { CarList } from './carList.svelte.ts';
	import CarTable from './CarTable.svelte';
	import CarView from './CarView.svelte';
	import Phones from './Phones.svelte';
	import { ProvaModel } from './prova.svelte.ts';
	import RollingView from './RollingView.svelte';
	import StatusBar from './StatusBar.svelte';
	import { hourOnDevice } from './texts.ts';

	let {
		user,
		evt,
		p,
		car,
		solving,
		onsolving
	}: {
		user: string;
		evt: string;
		p: string;
		car: number | null;
		/** The refused save to open, until it is open. */
		solving: string | null;
		onsolving: () => void;
	} = $props();

	// The page makes a new one of these for another prova or person ({#key}).
	const model = untrack(() => new ProvaModel(user, evt, p));
	onMount(() => model.start());

	// Back after the login ended or changed hands: ask at once.
	$effect(() => {
		if (session.status === 'loggedIn' && session.problem === null) untrack(() => void model.refresh());
	});

	const address = $derived(`/notas?evt=${encodeURIComponent(evt)}&p=${encodeURIComponent(p)}`);
	const layout = $derived(model.layout);
	const barProblem = $derived.by(() => {
		if (!layout) return null;
		if (model.error && model.error.httpStatus !== 0) return model.error.message;
		if (model.answeredAt === null && !session.problem && model.error) return 'Sem conexão: a lista é a da última vez que este aparelho abriu a prova.';
		if (model.error && model.answeredAt !== null) return `Sem conexão desde ${hourOnDevice(model.answeredAt)}: o que os outros salvaram depois não aparece.`;
		return null;
	});

	let news = $state('');
	/** Here, so that it stays while a car is open. */
	const list = new CarList();
	let lastCar = $state<number | null>(null);
	$effect(() => {
		if (car !== null) lastCar = car;
	});

	let wanted = $state('');
	const wantedNumber = $derived(/^\s*\d{1,6}\s*$/.test(wanted) ? Number(wanted) : null);
	const wantedCar = $derived(wantedNumber !== null && model.isPresent(wantedNumber) ? model.car(wantedNumber) : undefined);
	let hasAsked = $state(false);

	function goToCar(event: SubmitEvent) {
		event.preventDefault();
		hasAsked = true;
		if (!wantedCar) return;
		void goto(`${address}&carro=${wantedCar.number}`);
		wanted = '';
		hasAsked = false;
	}
</script>

<svelte:head><title>{car !== null ? `${car} - ` : ''}{layout?.name ?? 'Notas'} - {site.name}</title></svelte:head>

<StatusBar {user} problem={barProblem} />

{#if !layout}
	{#if model.error}
		<Notice kind="danger" title="Não foi possível abrir a prova">{model.error.message}</Notice>
		<div class="actions">
			<button type="button" class="button" onclick={() => model.refresh()}>Tentar de novo</button>
			<a class="button" href="/">Início</a>
		</div>
	{:else}
		<div class="loading" role="status" aria-label="Carregando">
			<span class="placeholder" style="height: 40px; width: 60%"></span>
			<span class="placeholder" style="height: 44px"></span>
			<span class="placeholder" style="height: 300px"></span>
		</div>
	{/if}
{:else}
	<div class="title">
		<h1>{layout.name}</h1>
		<TestMark event={{ test: model.isTest }} />
		<a href={layout.oldPageUrl}>{layout.kind === 'laps' ? 'Contagem de voltas' : 'Página da área do juiz'}</a>
	</div>
	{#if model.hasEnded}
		<EventEnded>{model.saves.length > 0 ? 'O que você salvou e não foi enviado continua neste aparelho: depois que o evento for reaberto, toque em "Tentar de novo".' : ''}</EventEnded>
	{/if}
	{#if layout.kind === 'rolling'}
		{#key `${car}`}
			<RollingView {model} onlyCar={car} {solving} {onsolving} {address} />
		{/key}
	{:else if car !== null}
		{#key car}
			<CarView {model} number={car} {solving} {onsolving} {address} {news} onnews={(text) => (news = text)} />
		{/key}
	{/if}
	{#if car === null}
		{#if layout.kind !== 'rolling'}
			<form class="find" onsubmit={goToCar} novalidate>
				<label for="find-car">Ir para o carro</label>
				<input id="find-car" bind:value={wanted} oninput={() => (hasAsked = false)} inputmode="numeric" autocomplete="off" enterkeyhint="go" aria-describedby="find-note" />
				<button type="submit" class="button primary">Abrir</button>
				<p id="find-note" role="status">
					{#if wantedCar}{wantedCar.team}{:else if hasAsked}O carro {wanted.trim() || '?'} não está presente nesta prova.{:else}{news}{/if}
				</p>
			</form>
		{:else}
			<h2 class="cars">Todos os carros</h2>
		{/if}
		<div class="tools">
			<Phones phones={model.phones} />
			<!-- Always in its place: it only becomes visible. -->
			<button type="button" class="button" class:hidden={!model.isOutdated} disabled={!model.isOutdated} onclick={() => model.adopt()}>A lista mudou: atualizar</button>
		</div>
		<CarTable {model} {list} {address} {lastCar} />
	{/if}
{/if}

<style>
	.title {
		margin-bottom: var(--space-4);
	}
	h1 {
		font: 700 28px/32px var(--font-display);
		overflow-wrap: anywhere;
	}
	.title a {
		display: inline-block;
		padding: var(--space-1) 0;
		color: var(--link);
		font-size: 15px;
	}
	.loading {
		display: grid;
		gap: var(--space-4);
	}
	.actions {
		display: flex;
		gap: var(--space-3);
		margin-top: var(--space-4);
	}
	.find {
		display: grid;
		grid-template-columns: auto 110px auto;
		align-items: center;
		justify-content: start;
		column-gap: var(--space-3);
	}
	.find label {
		font: 600 17px/22px var(--font-data);
	}
	.find input {
		height: 48px;
		min-width: 0;
		padding: 0 var(--space-3);
		border: 2px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 700 28px/32px var(--font-display);
	}
	.find p {
		grid-column: 1 / -1;
		/* One line, always. */
		height: 28px;
		overflow: hidden;
		color: var(--ink-muted);
		font: 600 15px/28px var(--font-data);
		text-overflow: ellipsis;
		white-space: nowrap;
	}
	.cars {
		margin: var(--space-8) 0 var(--space-2);
		font: 600 18px/24px var(--font-data);
	}
	.tools {
		display: grid;
		gap: var(--space-2);
		max-width: 720px;
		margin: var(--space-2) 0 var(--space-3);
	}
	.hidden {
		visibility: hidden;
	}
	@media (min-width: 720px) {
		.tools {
			grid-template-columns: 1fr auto;
		}
	}
</style>
