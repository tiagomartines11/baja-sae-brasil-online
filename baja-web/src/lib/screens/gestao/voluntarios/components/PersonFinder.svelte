<!-- Looks for a person by a part of the name, and lets one be chosen. The name goes in the body of the request, never in an address. -->
<script lang="ts" module>
	export interface Found {
		people: { id: number; name: string; nickname: string | null; note: string; isOut?: boolean }[];
		total: number;
	}
</script>

<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';

	let { hint, nobody, look, chosen = $bindable() }: { hint: string; nobody: string; look: (text: string) => Promise<Found>; chosen: number | null } = $props();
	let text = $state('');
	let found = $state.raw<Found | null>(null);
	// svelte-ignore state_referenced_locally (until the first search)
	let message = $state(hint);
	let newest = 0;

	async function find(event: SubmitEvent) {
		event.preventDefault();
		if (text.trim() === '') return;
		const mine = ++newest;
		message = 'Buscando…';
		found = null;
		chosen = null;
		try {
			const answer = await look(text);
			if (mine !== newest) return;
			found = answer;
			message = answer.total === 0 ? nobody : answer.total > answer.people.length ? `Mostrando ${answer.people.length} de ${answer.total}. Escreva mais do nome.` : '';
		} catch (cause) {
			if (mine === newest) message = cause instanceof ApiError ? cause.message : 'Tente de novo em instantes.';
		}
	}
</script>

<form onsubmit={find}>
	<label class="name"><span>Nome da pessoa</span><input class="input" type="search" maxlength="100" bind:value={text} /></label>
	<button type="submit" class="button">Buscar</button>
</form>
<!-- As tall with nobody as with eight: what is below stays where it is. -->
<div class="found" role="group" aria-label="Quem foi encontrado">
	<p role="status">{message}</p>
	{#each found?.people ?? [] as { id, name, nickname, note, isOut } (id)}
		<label class="choice">
			<input type="radio" name="person" value={id} disabled={isOut} bind:group={chosen} />
			<span>{name}{#if nickname !== null}&nbsp;({nickname}){/if}<small>{note}</small></span>
		</label>
	{/each}
</div>

<style>
	form {
		display: grid;
		grid-template-columns: 1fr auto;
		align-items: end;
		gap: var(--space-2);
	}
	.name {
		display: grid;
		gap: var(--space-1);
	}
	.found {
		height: 168px;
		overflow-y: auto;
		padding: var(--space-2);
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	.found p {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.choice {
		margin-top: var(--space-1);
	}
	small {
		display: block;
		color: var(--ink-muted);
		font-size: 14px;
		line-height: 20px;
	}
</style>
