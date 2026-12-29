<!-- Loads what the form of a car needs, and shows it: one that is there, or one more. -->
<script lang="ts">
	import type { EventCarPage, EventCars } from '#lib/api/appClient.ts';
	import { Loaded } from '#lib/screens/equipes/loaded.svelte.ts';
	import LoadFailed from '#lib/screens/equipes/LoadFailed.svelte';
	import CarPage from './CarPage.svelte';
	import NewCarPage from './NewCarPage.svelte';
	import { carsAddress } from './place.ts';

	let { event, number }: { event: string; number: number | 'new' } = $props();

	const list = new Loaded<EventCars>(() => `/cars?evt=${event}`);
	// The page is made anew for another car.
	// svelte-ignore state_referenced_locally
	const car = number === 'new' ? null : new Loaded<EventCarPage>(() => `/car?evt=${event}&car=${number}`);
	const failed = $derived(car !== null && car.error !== null && car.answer === null ? car : list.error !== null && list.answer === null ? list : null);
</script>

<p><a href={carsAddress(event)}>← Carros do evento</a></p>
{#if failed !== null && failed.error !== null}
	<LoadFailed title="Carro do evento" error={failed.error} refused="Você não cuida dos carros deste evento" help="Se deveria, fale com quem organiza o evento." onretry={() => failed.again()} />
{:else if list.answer === null || (car !== null && car.answer === null)}
	<div role="status" aria-label="Carregando"><span class="placeholder" style="height: 600px"></span></div>
{:else if car === null || car.answer === null}
	<NewCarPage {event} page={list.answer} {list} />
{:else}
	<CarPage {event} page={list.answer} {list} opened={car.answer} onchange={() => car.again()} />
{/if}

<style>
	a {
		color: var(--link);
	}
</style>
