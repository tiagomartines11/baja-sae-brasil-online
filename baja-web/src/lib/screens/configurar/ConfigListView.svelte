<!-- What the person may configure in an event. -->
<script lang="ts">
	import { site } from '#site';
	import EventEnded from '#lib/components/EventEnded.svelte';
	import PickerSheet from '#lib/components/PickerSheet.svelte';
	import TestMark from '#lib/components/TestMark.svelte';
	import { eventGroups, eventLabel } from '#lib/screens/inicio/homeView.ts';
	import { editAddress, newAddress, type ConfigList } from './configApi.ts';
	import { finishAddress } from './finalizar/finishApi.ts';
	import { linksAddress } from './links/linksApi.ts';

	let { list }: { list: ConfigList } = $props();

	const sections = $derived([
		{ kind: 'prova' as const, title: 'Provas', items: list.provas, mayCreate: list.may.create_prova && !list.event.finished, create: 'Nova prova' },
		{ kind: 'resultado' as const, title: 'Resultados', items: list.resultados, mayCreate: list.may.edit_resultados && !list.event.finished, create: 'Novo resultado' }
	]);
</script>

<svelte:head><title>Configurar - {site.name}</title></svelte:head>

<div class="page">
	<h1>Configurar</h1>
	<PickerSheet name="event" label="Evento" selectedLabel={eventLabel(list.event)} groups={eventGroups(list.events)} selectedValue={list.event.id} addressFor={(id) => `?evt=${id}`} />
	<TestMark event={list.event} />
	{#if list.event.finished}
		<div class="finished"><EventEnded>Cada configuração abre só para ver.</EventEnded></div>
	{/if}
	{#each sections as section (section.kind)}
		{#if section.items.length > 0 || section.mayCreate}
			<h2>{section.title}</h2>
			<ul>
				{#each section.items as item (item.id)}
					<li><a href={editAddress(list.event.id, section.kind, item.id)}><span>{item.id}</span> {item.name}</a></li>
				{/each}
			</ul>
			{#if section.mayCreate}<p class="create"><a class="button" href={newAddress(list.event.id, section.kind)}>{section.create}</a></p>{/if}
		{/if}
	{/each}
	{#if list.may.edit_menu}
		<h2>Para o público</h2>
		<ul>
			<li><a href={linksAddress(list.event.id)}>Links do evento</a></li>
			<li><a href={editAddress(list.event.id, 'menu', '')}>Menu do evento</a></li>
		</ul>
		<h2>Fim do evento</h2>
		<ul>
			<li><a href={finishAddress(list.event.id)}>{list.event.finished ? 'Resultado guardado e reabrir' : 'Finalizar evento'}</a></li>
		</ul>
	{/if}
	<p class="old">Excluir, clonar um evento e mudar os dados dele continuam nas páginas antigas, que estão no <a href="/?evt={list.event.id}">Início</a>.</p>
</div>

<style>
	.page {
		max-width: var(--size-prose);
		margin: 0 auto;
	}
	h1 {
		margin-bottom: var(--space-4);
		font: 700 32px/40px var(--font-display);
	}
	h2 {
		margin: var(--space-6) 0 var(--space-2);
		font: 600 18px/24px var(--font-data);
	}
	.finished,
	.create {
		margin-top: var(--space-3);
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
		min-height: 48px;
		padding: var(--space-2) var(--space-4);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 600 17px/24px var(--font-data);
		text-decoration: none;
	}
	li a:hover {
		border-color: var(--action);
	}
	li span {
		flex: none;
		min-width: 72px;
		color: var(--ink-muted);
	}
	.old {
		margin-top: var(--space-8);
		color: var(--ink-muted);
		font-size: 15px;
	}
	.old a {
		color: var(--link);
	}
</style>
