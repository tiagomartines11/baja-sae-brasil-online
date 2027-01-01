<!--
	One person in a card: what opens when a name is touched on Mapa, Dia, Pessoas
	and Seleção. Enough to choose somebody for a place without leaving the page.

	WHAT IT NEVER HAS: the CPF, what they eat, the reasons and notes of HR, and
	what they answered about teams. The server does not send them here.
-->
<script lang="ts">
	import PersonPhoto from '#lib/components/PersonPhoto.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import { ApiError } from '#lib/api/client.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { MANAGE_VOLUNTEERS_PATH } from '#lib/site/navigation.ts';
	import { whichDay, type AllocatedPerson } from '../allocation.ts';
	import { summaryDays, type PersonSummary } from '../map.ts';
	import { API, educationLine } from '../words.ts';
	import SideWindow from './SideWindow.svelte';

	let { program, round, person, onBoard, onmove, onclose }: {
		program: string;
		round: number;
		/** The name is on the page already, so the window opens with it. */
		person: { id: number; name: string };
		/** The same person on the allocation, which also knows whether they said that they come. */
		onBoard?: AllocatedPerson;
		/** To move them, swap, replace, take off, and the history. Left out: this user may not, or it is not the time. */
		onmove?: () => void;
		onclose: () => void;
	} = $props();

	let data = $state.raw<PersonSummary | null>(null);
	let error = $state('');
	async function load() {
		error = '';
		try {
			data = await session.get<PersonSummary>(`${API}/round/person?prog=${program}&round=${round}&person=${person.id}`);
		} catch (cause) {
			error = cause instanceof ApiError ? cause.message : 'Não foi possível abrir. Tente de novo.';
		}
	}
	void load();
	const WHERE = { allocation: 'O que faz em cada dia', proposal: 'O que faria, pela proposta da seleção', none: 'Quando pode vir' };
</script>

<SideWindow title={person.name} under={data?.nickname ?? ''} {onclose}>
	{#if data !== null}
		<div class="card">
			<PersonPhoto code={data.photo} name={data.name} pixels={112} />
			<div>
				<strong>{data.role ?? 'Sem cargo'}</strong>
				{#if data.rank !== null && data.rank !== data.role}<span>{data.rank}</span>{/if}
				{#if data.works_in !== null}<span>Trabalha em {data.works_in}</span>{/if}
				{#if onBoard !== undefined}
					<span>{onBoard.has_confirmed ? 'Confirmou presença' : 'Ainda não confirmou presença'}</span>
					{#if onBoard.included !== null}<span>Entrou sem inscrição{onBoard.included.must_complete ? ', e falta completar o cadastro' : ''}</span>{/if}
				{/if}
			</div>
		</div>

		<h3>{WHERE[data.source]}</h3>
		<dl>
			{#each summaryDays(data, onBoard !== undefined && onBoard.included !== null) as one, place (place)}<div><dt>{whichDay(one.day)}</dt><dd>{one.text}{#if one.hours !== ''}<small>{one.hours}</small>{/if}</dd></div>{/each}
		</dl>

		<h3>O que pediu</h3>
		{#if data.asked.length > 0}<ol>{#each data.asked as { id, name } (id)}<li>{name}</li>{/each}</ol>{:else}<p>Não pediu nenhuma atividade.</p>{/if}

		<h3>Onde já trabalhou</h3>
		{#if data.worked.length > 0}<ul>{#each data.worked as one (`${one.year} ${one.event}`)}<li>{one.event.includes(String(one.year)) ? one.event : `${one.event}, ${one.year}`}<small>{one.activities.join(', ')}</small></li>{/each}</ul>{:else}<p>Nada registrado.</p>{/if}

		<h3>Formação</h3>
		{#if data.education.length > 0}<ul>{#each data.education as one, place (place)}<li>{educationLine(one)}</li>{/each}</ul>{:else}<p>Nada registrado.</p>{/if}

		{#if data.contact !== null}
			<h3>Contato</h3>
			<div class="contact">
				<span>{data.contact.phone ?? 'Sem telefone'}</span>
				<WhatsAppButton phone={data.contact.phone} name={data.name} />
				{#if data.contact.email !== null}<a href="mailto:{data.contact.email}">{data.contact.email}</a>{/if}
			</div>
		{/if}
	{:else if error !== ''}
		<p class="error" role="alert">{error}</p>
		<button type="button" class="button" onclick={load}>Tentar de novo</button>
	{:else}
		<div class="loading" role="status" aria-label="Carregando">{#each [112, 24, 120, 24, 72] as height, row (row)}<span class="placeholder" style:height="{height}px"></span>{/each}</div>
	{/if}
	{#snippet footer()}
		{#if onmove !== undefined}<button type="button" class="button primary" onclick={onmove}>Mudar, trocar ou tirar</button>{/if}
		<!-- Its room is there from the beginning, so the button above stays where it is. -->
		<p class="whole">{#if data !== null && data.registration !== null}<a href="{MANAGE_VOLUNTEERS_PATH}/cadastro?prog={program}&id={data.registration}">Abrir o perfil completo</a>{/if}</p>
	{/snippet}
</SideWindow>

<style>
	.card {
		display: flex;
		gap: var(--space-4);
		min-height: 112px;
	}
	.card span,
	.card strong,
	small {
		display: block;
	}
	strong {
		font: 600 17px/24px var(--font-data);
	}
	h3 {
		margin: var(--space-6) 0 var(--space-1);
		color: var(--ink-muted);
		font: 600 15px/22px var(--font-data);
	}
	dl,
	ul,
	ol {
		margin: 0;
	}
	ul {
		padding: 0;
		list-style: none;
	}
	ol {
		padding-left: var(--space-6);
	}
	li {
		padding: var(--space-1) 0;
		overflow-wrap: anywhere;
	}
	dl > div {
		display: flex;
		justify-content: space-between;
		gap: var(--space-4);
		padding: var(--space-2) 0;
		border-top: 1px solid var(--line);
	}
	dt {
		flex: none;
		color: var(--ink-muted);
	}
	dd {
		margin: 0;
		text-align: right;
		overflow-wrap: anywhere;
	}
	small {
		color: var(--ink-muted);
		font-size: 14px;
	}
	.contact {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-1) var(--space-4);
		overflow-wrap: anywhere;
	}
	a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
		overflow-wrap: anywhere;
	}
	.contact :global(.button) {
		color: var(--ink);
	}
	.whole {
		min-height: 44px;
	}
	.error {
		margin-bottom: var(--space-3);
		color: var(--danger);
	}
	.loading {
		display: grid;
		gap: var(--space-3);
	}
</style>
