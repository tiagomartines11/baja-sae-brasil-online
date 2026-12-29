<!-- Who goes there? A list to press on, in groups, with a search by name that asks the server for nothing. -->
<script lang="ts" module>
	import type { AllocatedPerson } from '../allocation.ts';

	export interface Candidate {
		person: AllocatedPerson;
		/** What helps to choose: "2 vezes nesta atividade", where they are now. */
		note: string;
		warnings: string[];
	}
	export interface Group {
		title: string;
		/** When it has nobody. */
		empty: string;
		people: Candidate[];
	}
</script>

<script lang="ts">
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import { isCalled } from '../allocation.ts';

	let { groups, onchoose }: { groups: Group[]; onchoose: (person: AllocatedPerson) => void } = $props();
	let text = $state('');
</script>

<label class="search"><span>Buscar pelo nome</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
{#each groups as { title, empty, people } (title)}
	{@const shown = people.filter(({ person }) => isCalled(person, text))}
	<h3>{title}</h3>
	{#each shown as { person, note, warnings } (person.id)}
		<button type="button" class="person" onclick={() => onchoose(person)}>
			<PersonPhoto code={person.photo} name={person.name} />
			<span>
				<strong>{person.name}{person.nickname === null ? '' : ` (${person.nickname})`}</strong>
				<span class="muted">{[person.role ?? 'Sem cargo', note].filter((part) => part !== '').join(' · ')}</span>
				{#each warnings as warning (warning)}<span class="warning">⚠ {warning}</span>{/each}
			</span>
		</button>
	{:else}<p>{people.length === 0 ? empty : 'Ninguém com este nome.'}</p>{/each}
{/each}

<style>
	.search {
		display: grid;
		gap: var(--space-1);
		color: var(--ink-muted);
		font-size: 15px;
	}
	h3 {
		margin: var(--space-4) 0 var(--space-2);
		color: var(--ink-muted);
		font: 600 15px/22px var(--font-data);
	}
	p,
	.muted {
		color: var(--ink-muted);
	}
	.person {
		display: flex;
		gap: var(--space-3);
		width: 100%;
		min-height: 58px;
		margin-bottom: var(--space-2);
		padding: var(--space-2) var(--space-3);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
		background: var(--surface);
		color: var(--ink);
		font: 400 15px/20px var(--font-body);
		text-align: left;
		cursor: pointer;
		overflow-wrap: anywhere;
	}
	.person:hover {
		border-color: var(--action);
	}
	.person > span {
		min-width: 0;
	}
	.person span > span,
	strong {
		display: block;
	}
	strong {
		font: 600 16px/20px var(--font-data);
	}
	.warning {
		color: var(--warn);
	}
</style>
