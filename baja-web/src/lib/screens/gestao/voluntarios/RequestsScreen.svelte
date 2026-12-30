<!-- The people head judges asked for: who asked, for whom and why. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { HeldHeight } from '#lib/screens/perfil/heldHeight.svelte.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import LoadedPage from '#lib/session/LoadedPage.svelte';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import RequestDialog from './components/RequestDialog.svelte';
	import { requestsLine, type HeadJudgeRequests, type RoundHead } from './rounds.ts';
	import { API, registrationAddress, type ManagedProgram } from './words.ts';

	let { program, round }: { program: ManagedProgram; round: RoundHead } = $props();
	const screen = loadScreen<HeadJudgeRequests>(() => `${API}/round/requests?prog=${program.id}&round=${round.id}`);
	const box = new HeldHeight();
	let isAdding = $state(false);
	let withdrawing = $state.raw<HeadJudgeRequests['requests'][number] | null>(null);

	function show(answer: HeadJudgeRequests) {
		box.beforeChange();
		screen.data = answer;
	}
	async function withdraw() {
		show(await session.send<HeadJudgeRequests>('POST', `${API}/round/requests/withdraw?prog=${program.id}`, { round: round.id, request: withdrawing?.id }));
	}
</script>

<LoadedPage {screen} visitorText="Entre com a sua conta do fórum para cuidar dos voluntários.">
	{#snippet children(data: HeadJudgeRequests)}
		<p>{requestsLine(data.limit, data.has_rules)}</p>
		<p class="add"><button type="button" class="button" onclick={() => (isAdding = true)}>Anotar um pedido</button></p>
		<div bind:this={box.element} style:min-height={box.style}>
			<ul>
				{#each data.requests as request (request.id)}
					<li>
						{#if request.registration_id === null}<strong>{request.name}</strong>{:else}<a href={registrationAddress(program.id, request.registration_id)}>{request.name}</a>{/if}
						<span>{request.asked_by}: {request.reason}</span>
						<span class="muted">{momentLabel(request.at)}{#if request.by !== null}, anotado por {request.by}{/if}</span>
						{#if data.published_at === null}
							<button type="button" class="as-link" onclick={() => (withdrawing = request)}>Retirar<span class="visually-hidden"> o pedido por {request.name}</span></button>
						{/if}
					</li>
				{:else}
					<li>Nenhum pedido anotado.</li>
				{/each}
			</ul>
		</div>
	{/snippet}
</LoadedPage>

{#if isAdding}<RequestDialog {program} {round} ondone={show} onclose={() => (isAdding = false)} />{/if}
{#if withdrawing !== null}
	<ConfirmDialog title="Retirar o pedido por {withdrawing.name}?" confirmLabel="Retirar" confirm={withdraw} onclose={() => (withdrawing = null)}>
		<p>A pessoa continua inscrita. Só o pedido deixa de contar.</p>
	</ConfirmDialog>
{/if}

<style>
	.add {
		margin: var(--space-4) 0;
	}
	ul {
		max-width: 760px;
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		justify-items: start;
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	a,
	strong {
		font: 600 16px/24px var(--font-data);
	}
	a {
		color: var(--link);
	}
	.muted {
		color: var(--ink-muted);
	}
</style>
