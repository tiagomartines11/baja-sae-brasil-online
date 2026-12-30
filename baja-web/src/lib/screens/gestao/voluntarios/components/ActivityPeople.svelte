<!--
	Who works in an activity, for who leads it: where, when, and whether they
	said that they are coming. Their phone is there once they did.
-->
<script lang="ts">
	import { onMount } from 'svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { placeLine, type ActivityPerson } from '../demand.ts';
	import { demandQuery } from '../demandBoard.svelte.ts';
	import { PagedList } from '../pagedList.svelte.ts';
	import { API, PART_STATE } from '../words.ts';
	import ListToolbar from './ListToolbar.svelte';

	let { program, activity }: { program: string; activity: number } = $props();
	// svelte-ignore state_referenced_locally (another activity is another list)
	const list = new PagedList<ActivityPerson, Record<string, string>>(`${API}/activity/people${demandQuery(program, activity)}`, {});
	onMount(() => void list.load(1));
	const items = $derived(list.current?.items ?? []);
	const isWaiting = (person: ActivityPerson) => person.state === 'selecionado';
</script>

<p class="muted">O telefone aparece quando a pessoa confirma que vai.</p>
<ListToolbar {list} nobody="Ninguém ainda.">
	<!-- Another page is another list: no line slides to a new place. -->
	{#key items}
		<ul class:is-loading={list.isLoading}>
			{#each items as person (person.id)}
				<li>
					<div class="who">
						<strong>{person.name}</strong>{#if person.nickname !== null}&nbsp;<span class="muted">({person.nickname})</span>{/if}
						<span class="muted line">{person.role ?? 'Sem cargo'}. {isWaiting(person) ? 'Ainda não confirmou' : PART_STATE[person.state]}</span>
						{#each person.places as place (place.line)}<span class="line">{placeLine(place)}</span>{/each}
					</div>
					{#if person.phone !== null}
						<div class="phone"><span>{person.phone}</span><WhatsAppButton phone={person.phone} name={person.name} /></div>
					{:else if !isWaiting(person)}
						<div class="phone muted">Sem telefone no cadastro</div>
					{/if}
				</li>
			{/each}
		</ul>
	{/key}
</ListToolbar>

<style>
	ul {
		max-width: 760px;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.is-loading {
		opacity: 0.6;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		justify-content: space-between;
		gap: var(--space-2) var(--space-4);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	.who {
		flex: 1 1 260px;
	}
	strong {
		font: 600 16px/24px var(--font-data);
	}
	.line {
		display: block;
	}
	.muted {
		color: var(--ink-muted);
	}
	.phone {
		display: flex;
		align-items: center;
		gap: var(--space-3);
	}
</style>
