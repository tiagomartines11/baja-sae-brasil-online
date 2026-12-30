<!--
	Who leads each activity of a round, how to reach them, and whether they can
	already open the demand page. SAE's staff read it, without the last part.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import WhatsAppButton from '#lib/components/WhatsAppButton.svelte';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import LeaderDialog from './components/LeaderDialog.svelte';
	import { NO_ACCESS, type Leaders } from './demand.ts';
	import type { RoundHead } from './rounds.ts';
	import { API, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const screen = loadScreen<Leaders>(() => `${API}/round/leaders?prog=${program.id}&round=${round.id}`);

	type Activity = Leaders['activities'][number];
	type Leader = Activity['leaders'][number];
	let open = $state.raw<{ activity: Activity; leader: Leader | null } | null>(null);
	let outcome = $state('');
	let isBusy = $state(false);

	async function change(what: 'appoint' | 'remove', activity: Activity, person: number) {
		const answer = await session.send<Leaders>('POST', `${API}/round/leaders/${what}?prog=${program.id}`, { round: round.id, activity: activity.id, person });
		screen.data = answer;
		const now = answer.activities.find(({ id }) => id === activity.id)?.leaders.find((one) => one.person === person);
		outcome = now === undefined ? 'Pronto: não lidera mais.' : now.problem === null ? `${now.name} já pode escrever a demanda de ${activity.name}.` : `${now.name} lidera ${activity.name}, mas ainda não tem acesso. Veja abaixo.`;
	}
	async function again(activity: Activity, person: number) {
		isBusy = true;
		try {
			await change('appoint', activity, person);
		} catch (cause) {
			outcome = cause instanceof ApiError ? cause.message : 'Não deu certo. Tente de novo em instantes.';
		} finally {
			isBusy = false;
		}
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(data: Leaders)}
		<p>Quem lidera uma atividade escreve a demanda dela, em “Atividades que lidero”, no menu do site.</p>
		<!-- Always as tall: a message moves nothing. Who changes nothing gets no message. -->
		{#if data.may_change}<p class="outcome" role="status">{outcome}</p>{/if}
		<!-- Another answer is another list. -->
		{#key data}
			<ul>
				{#each data.activities as activity (activity.id)}
					<li style:margin-left="{activity.level * 20}px">
						<h2>{activity.name}</h2>
						{#each activity.leaders as leader (leader.person)}
							<div class="leader">
								<strong>{leader.name}</strong>
								{#if data.may_change}<button type="button" class="as-link" disabled={isBusy} onclick={() => (open = { activity, leader })}>Tirar<span class="visually-hidden"> {leader.name} de {activity.name}</span></button>{/if}
								<div class="contact">
									{#if leader.phone !== null}<span>{leader.phone}</span><WhatsAppButton phone={leader.phone} name={leader.name} />{:else}<span>Sem telefone</span>{/if}
									<span>{leader.email ?? 'Sem e-mail'}</span>
								</div>
								{#if leader.problem !== null}
									<p>{NO_ACCESS[leader.problem].text}</p>
									{#if data.may_change && NO_ACCESS[leader.problem].again}<button type="button" class="as-link" disabled={isBusy} onclick={() => again(activity, leader.person)}>Nomear de novo<span class="visually-hidden"> {leader.name} em {activity.name}</span></button>{/if}
								{/if}
							</div>
						{:else}
							<p class="muted">Ninguém ainda.</p>
						{/each}
						{#if data.may_change}<button type="button" class="as-link" disabled={isBusy} onclick={() => (open = { activity, leader: null })}>Nomear<span class="visually-hidden"> alguém para {activity.name}</span></button>{/if}
					</li>
				{/each}
			</ul>
		{/key}
		{#if !data.may_change}<p class="muted">Quem nomeia é o RH de voluntários.</p>{/if}
	{/snippet}
</LoadedPage>

{#if open !== null}
	{@const { activity, leader } = open}
	{#if leader === null}
		<LeaderDialog program={program.id} round={round.id} activity={activity.name} appoint={(person) => change('appoint', activity, person)} onclose={() => (open = null)} />
	{:else}
		<ConfirmDialog title="Tirar {leader.name} de {activity.name}?" confirmLabel="Tirar" confirm={() => change('remove', activity, leader.person)} onclose={() => (open = null)}>
			<p>A pessoa deixa de abrir a página da demanda desta atividade. O que ela escreveu continua valendo.</p>
		</ConfirmDialog>
	{/if}
{/if}

<style>
	.outcome {
		min-height: 48px;
		padding-top: var(--space-2);
		color: var(--ok);
		font: 600 15px/20px var(--font-data);
	}
	ul {
		max-width: 760px;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	.leader {
		padding: var(--space-1) 0;
	}
	.leader strong {
		margin-right: var(--space-3);
	}
	.contact {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-1) var(--space-3);
		min-height: 44px;
	}
	.leader p {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.muted {
		color: var(--ink-muted);
	}
	@media (max-width: 899px) {
		/* Three lines. */
		.outcome {
			min-height: 68px;
		}
	}
</style>
