<!-- Lets a person of a team take numbers by themselves, with their forum account. -->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import type { Content } from '../managing.ts';
	import { wholeNumber } from '../place.ts';

	let { query, teams, onclose }: { /** The queue, as the API's addresses name it. */ query: string; teams: Content['teams']; onclose: () => void } = $props();

	let username = $state('');
	let typedCar = $state('');
	let isSending = $state(false);
	let wrong = $state.raw<Record<string, string>>({});
	let said = $state.raw<{ kind: 'info' | 'danger'; text: string } | null>(null);
	const car = $derived(wholeNumber(typedCar, 6));
	const team = $derived(teams.find((one) => one.car === car) ?? null);

	async function give(event: SubmitEvent) {
		event.preventDefault();
		if (isSending) return;
		wrong = {};
		said = null;
		if (car === null) {
			wrong = { car: 'Informe o número do carro.' };
			return;
		}
		isSending = true;
		try {
			const answer = await session.send<{ username: string; car: number }>('POST', `/queue/access?${query}`, { username, car }, AbortSignal.timeout(10_000));
			said = { kind: 'info', text: `Pronto: ${answer.username} pode tirar senha para o carro ${answer.car}.` };
			username = '';
			typedCar = '';
		} catch (cause) {
			wrong = cause instanceof ApiError ? cause.fields : {};
			said = { kind: 'danger', text: cause instanceof ApiError ? cause.message : 'Não foi possível.' };
		} finally {
			isSending = false;
		}
	}
</script>

<form onsubmit={give}>
	<p>A pessoa passa a tirar, trocar e devolver a senha deste carro nesta fila.</p>
	<label for="access-name">Usuário do fórum</label>
	<input id="access-name" bind:value={username} autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="45" aria-describedby="access-name-wrong" />
	<p class="wrong" id="access-name-wrong">{wrong.username ?? ''}</p>
	<label for="access-car">Número do carro</label>
	<input id="access-car" bind:value={typedCar} inputmode="numeric" autocomplete="off" maxlength="6" aria-describedby="access-car-wrong" />
	<p class="wrong" id="access-car-wrong">{#if wrong.car}{wrong.car}{:else}<span class="team">{team?.team ?? ''}</span>{/if}</p>
	<p class="said {said?.kind ?? ''}" role="status">{said?.text ?? ''}</p>
	<button type="submit" class="button primary" disabled={isSending}>Dar acesso</button>
	<button type="button" class="button quiet" onclick={onclose}>Fechar</button>
</form>

<style>
	form {
		display: grid;
		gap: var(--space-2);
	}
	label {
		font: 600 15px/20px var(--font-data);
	}
	input {
		height: var(--size-touch);
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 500 17px/24px var(--font-data);
	}
	.wrong {
		min-height: 20px;
		color: var(--danger);
		font: 600 14px/20px var(--font-data);
	}
	.team {
		color: var(--ink-muted);
	}
	.said {
		min-height: 48px;
		font: 600 16px/24px var(--font-data);
	}
	.danger {
		color: var(--danger);
	}
	.info {
		color: var(--ok);
	}
</style>
