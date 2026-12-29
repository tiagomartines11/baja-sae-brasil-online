<!-- What those with a place still have to do: how each item is going, and who is missing what. -->
<script lang="ts">
	import { onMount } from 'svelte';
	import Notice from '#lib/components/Notice.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import ListToolbar from './components/ListToolbar.svelte';
	import ItemTotalsDialog from './components/ItemTotalsDialog.svelte';
	import PersonItems from './components/PersonItems.svelte';
	import { goingLine, type MissingPerson, type PersonItem, type RoundItem, type RoundItems } from './items.ts';
	import { PagedList } from './pagedList.svelte.ts';
	import { roundAddress, type RoundHead } from './rounds.ts';
	import { API, registrationAddress, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const address = $derived(`${API}/round/items?prog=${program.id}&round=${round.id}`);
	const screen = loadScreen<RoundItems>(() => address);
	// svelte-ignore state_referenced_locally (another round makes another screen: WithRound)
	const list = new PagedList<MissingPerson, { item: string; late: string }>(`${API}/round/items/people?prog=${program.id}`, { item: '', late: '' }, { round: round.id });
	/** Another list: its rows are new ones, and none of them slides to where it is now. */
	let lists = $state(0);
	let totalsOf = $state.raw<RoundItem | null>(null);

	onMount(() => void show());
	async function show(change?: Partial<{ item: string; late: string }>) {
		await (change === undefined ? list.load() : list.filter(change));
		if (list.error === '') lists++;
	}
	/** The counts, which are above. Without them the page is still right about the person. */
	const count = async () => {
		screen.data = await session.get<RoundItems>(address).catch(() => screen.data);
	};
	async function refresh() {
		list.outcome = '';
		await Promise.all([show(), count()]);
	}
	function changed(person: MissingPerson, items: PersonItem[]) {
		if (list.current !== null) list.current = { ...list.current, items: list.current.items.map((other) => (other.id === person.id ? { ...other, items } : other)) };
		list.outcome = `Guardado: ${person.name}.`;
		void count();
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(page: RoundItems)}
		{#if page.published_at === null}
			<Notice title="O resultado ainda não saiu">Só pedimos algo a quem tem lugar, depois da <a href={roundAddress(program.id, round.id, 'publicar')}>publicação</a>.</Notice>
		{:else if page.items.length === 0}
			<p>Esta rodada não pede nada a quem tem lugar.</p>
		{:else}
			<ul class="going">
				{#each page.items as item (item.id)}<li><strong>{item.name}</strong>{#key goingLine(item)}<span>{goingLine(item)}</span>{/key}
						{#if item.kind === 'perguntas'}<button type="button" class="button" aria-label="Ver totais: {item.name}" onclick={() => (totalsOf = item)}>Ver totais</button>{/if}
					</li>{/each}
			</ul>
			<div class="filters">
				<label>
					<span>O que falta</span>
					<select class="input" value={list.filters.item} onchange={(change) => show({ item: change.currentTarget.value })}>
						<option value="">Qualquer coisa</option>
						{#each page.items as item (item.id)}<option value={String(item.id)}>{item.name}</option>{/each}
					</select>
				</label>
				<label>
					<span>Prazo</span>
					<select class="input" value={list.filters.late} onchange={(change) => show({ late: change.currentTarget.value })}>
						<option value="">Todos</option>
						<option value="sim">Só com atraso</option>
					</select>
				</label>
			</div>
			<ListToolbar {list} nobody="Não falta nada a ninguém, com esses filtros.">
				{#snippet button()}<button type="button" class="button" disabled={list.isLoading} onclick={refresh}>Atualizar a lista</button>{/snippet}
				{#key lists}
					<ul class="people" class:is-loading={list.isLoading}>
						{#each list.current?.items ?? [] as person (person.id)}
							<li>
								<div class="who">
									{#if person.registration !== null}<a href={registrationAddress(program.id, person.registration)}>{person.name}</a>{:else}<strong>{person.name}</strong>{/if}
									<div class="phone">{#if person.phone !== null}<span>{person.phone}</span><WhatsAppButton phone={person.phone} name={person.name} />{:else}<span class="muted">Sem telefone</span>{/if}</div>
								</div>
								<div class="what"><PersonItems program={program.id} round={round.id} person={person.id} name={person.name} items={person.items} onchanged={program.may_prepare ? (items) => changed(person, items) : undefined} /></div>
							</li>
						{/each}
					</ul>
				{/key}
			</ListToolbar>
		{/if}
	{/snippet}
</LoadedPage>

{#if totalsOf !== null}<ItemTotalsDialog program={program.id} round={round.id} item={totalsOf} onclose={() => (totalsOf = null)} />{/if}

<style>
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	.going {
		display: grid;
		align-items: start;
		gap: var(--space-4) var(--space-6);
		margin-bottom: var(--space-6);
	}
	.going strong {
		display: block;
		font: 600 16px/24px var(--font-data);
	}
	.going span {
		display: block;
		/* Two lines on a phone, whatever it says. */
		min-height: 48px;
		color: var(--ink-muted);
		line-height: 24px;
	}
	.filters {
		display: grid;
		gap: var(--space-3);
	}
	.filters label {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 24px;
	}
	.is-loading {
		opacity: 0.6;
	}
	.people li {
		display: grid;
		gap: var(--space-2) var(--space-6);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	a {
		color: var(--link);
	}
	.who > a,
	.who > strong {
		font: 600 16px/24px var(--font-data);
	}
	.phone {
		display: flex;
		align-items: center;
		gap: var(--space-3);
		min-height: 48px;
	}
	.muted {
		color: var(--ink-muted);
	}
	@media (min-width: 600px) {
		.going,
		.filters {
			grid-template-columns: 1fr 1fr;
		}
		.filters {
			max-width: 640px;
		}
	}
	@media (min-width: 900px) {
		.going span {
			min-height: 24px;
		}
		.going .button {
			margin-top: var(--space-2);
		}
		.people li {
			grid-template-columns: 280px 1fr;
		}
	}
</style>
