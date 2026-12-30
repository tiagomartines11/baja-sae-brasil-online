<!-- Everybody of a round, in whatever state: to find somebody, refuse them, or write down what they told HR. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { session } from '#lib/session/session.svelte.ts';
	import ChangesDialog from './components/ChangesDialog.svelte';
	import FilterBar from './components/FilterBar.svelte';
	import ItemsDialog from './components/ItemsDialog.svelte';
	import ListToolbar from './components/ListToolbar.svelte';
	import PersonDecisionDialog from './components/PersonDecisionDialog.svelte';
	import Unpublished from './components/Unpublished.svelte';
	import { placeLine } from './demand.ts';
	import { PagedList } from './pagedList.svelte.ts';
	import type { RoundHead } from './rounds.ts';
	import { STATE_FLAG, type RoundCandidate, type State } from './waitlist.ts';
	import { API, PART_STATE, registrationAddress, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	// svelte-ignore state_referenced_locally (another round makes another screen: WithRound)
	const list = new PagedList<RoundCandidate, { state: string; included: string; text: string }>(`${API}/round/people?prog=${program.id}`, { state: '', included: '', text: '' }, { round: round.id });
	let deciding = $state.raw<RoundCandidate | null>(null);
	let reading = $state.raw<RoundCandidate | null>(null);
	/** Whose items are open. */
	let asked = $state.raw<RoundCandidate | null>(null);
	const boxes: Record<number, HTMLElement> = {};
	/** How tall the text of a person was before a decision made it shorter: what is below stays where it is. */
	let held = $state.raw<Record<number, number>>({});
	/** Another list: its rows are new ones, and none of them slides to where it is now. */
	let lists = $state(0);

	onMount(() => void show());
	const show = async (change?: Partial<{ state: string; included: string; text: string }>) => {
		await (change === undefined ? list.load() : list.filter(change));
		if (list.error !== '') return;
		held = {};
		lists++;
	};

	async function decide(person: RoundCandidate, to: State, reason: string) {
		const now = await session.send<Pick<RoundCandidate, 'id' | 'state' | 'may_become'>>('POST', `${API}/round/people/decide?prog=${program.id}`, { round: round.id, person: person.id, seen: person.state, to, reason });
		held = { ...held, [person.id]: boxes[person.id]?.offsetHeight ?? 0 };
		// Only a confirmation keeps the place.
		const places = now.state === 'confirmado' ? person.places : [];
		if (list.current !== null) list.current = { ...list.current, items: list.current.items.map((item) => (item.id === person.id ? { ...item, ...now, position: null, places } : item)) };
		list.error = '';
		list.outcome = `Guardado. ${person.name}: agora ${PART_STATE[now.state].toLowerCase()}.`;
	}
</script>

<FilterBar text={list.filters.text} onsearch={(text) => show({ text })}>
	<label>
		<span>Situação</span>
		<select class="input" value={list.filters.state} onchange={(change) => show({ state: change.currentTarget.value })}>
			<option value="">Todas</option>
			{#each Object.entries(PART_STATE) as [state, name] (state)}<option value={state}>{name}</option>{/each}
		</select>
	</label>
	<label>
		<span>Inscrição</span>
		<select class="input" value={list.filters.included} onchange={(change) => show({ included: change.currentTarget.value })}>
			<option value="">Todas</option>
			<option value="all">Quem entrou sem inscrição</option>
			<option value="must_complete">Sem inscrição, e falta completar o cadastro</option>
		</select>
	</label>
</FilterBar>
<ListToolbar {list} nobody="Ninguém, com esses filtros.">
	{#snippet button()}<button type="button" class="button" disabled={list.isLoading} onclick={() => show()}>Atualizar a lista</button>{/snippet}
	<Unpublished mayPrepare={program.may_prepare} isUnpublished={list.current?.items.some((person) => person.is_unpublished) ?? false} />
	{#key lists}<ul class:is-loading={list.isLoading}>
		{#each list.current?.items ?? [] as person (person.id)}
			<li>
				<PersonPhoto code={person.photo} name={person.name} pixels={48} />
				<div class="who" bind:this={boxes[person.id]} style:min-height={held[person.id] === undefined ? undefined : `${held[person.id]}px`}>
					<!-- Written anew when it changes, so that no text slides. -->
					{#key person.state}
						{#if person.registration !== null}<a href={registrationAddress(program.id, person.registration)}>{person.name}</a>{:else}<strong>{person.name}</strong>{/if}
						<span class="line muted">{[person.nickname, person.role ?? 'Sem cargo'].filter((part) => part !== null).join(', ')}</span>
						<span class="line"><StatusFlag kind={STATE_FLAG[person.state]} text={PART_STATE[person.state]} />{#if person.position !== null}&nbsp;{person.position}º da espera{/if}</span>
						{#if person.included !== null}<span class="line">Entrou sem inscrição{person.included.must_complete ? ', e falta completar o cadastro' : ''}</span>{/if}
						{#each person.places as place (place.line)}<span class="line">{placeLine(place)}</span>{/each}
					{/key}
				</div>
				<div class="phone">{#if person.phone !== null}<span>{person.phone}</span><WhatsAppButton phone={person.phone} name={person.name} />{:else}<span class="muted">Sem telefone</span>{/if}</div>
				<div class="buttons">
					<button type="button" class="button" onclick={() => (reading = person)}>Histórico<span class="visually-hidden"> de {person.name}</span></button>
					<button type="button" class="button" onclick={() => (asked = person)}>Pendências<span class="visually-hidden"> de {person.name}</span></button>
					{#if program.may_approve}<button type="button" class="button" onclick={() => person.may_become.length > 0 && (deciding = person)} aria-disabled={person.may_become.length === 0}>Decidir<span class="visually-hidden"> sobre {person.name}</span></button>{/if}
				</div>
			</li>
		{/each}
	</ul>{/key}
</ListToolbar>

{#if deciding !== null}
	{@const person = deciding}
	<PersonDecisionDialog {person} decide={(to, reason) => decide(person, to, reason)} onclose={() => (deciding = null)} />
{/if}
{#if asked !== null}<ItemsDialog program={program.id} mayPrepare={program.may_prepare} round={round.id} person={asked} onclose={() => (asked = null)} />{/if}
{#if reading !== null}<ChangesDialog program={program.id} round={round.id} person={reading} onclose={() => (reading = null)} />{/if}

<style>
	ul {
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
		align-items: start;
		gap: var(--space-2) var(--space-4);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	.who {
		/* Narrow enough to stay beside the photo on a phone. */
		flex: 1 1 220px;
	}
	a,
	.who strong {
		font: 600 16px/24px var(--font-data);
	}
	a {
		color: var(--link);
	}
	.line {
		display: block;
		min-height: 24px;
		line-height: 24px;
	}
	.muted {
		color: var(--ink-muted);
	}
	.phone,
	.buttons {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-3);
		min-height: 48px;
	}
</style>
