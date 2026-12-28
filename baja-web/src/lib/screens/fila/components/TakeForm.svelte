<!-- A number for a team that cannot take it by itself. The window stays open for the next team. -->
<script lang="ts">
	import { isOpen as isOpenStatus, type Content, type ManagedNumber } from '../managing.ts';
	import { wholeNumber } from '../place.ts';

	let {
		numbers,
		teams,
		isOpen,
		allowsMultiple,
		isOff,
		said,
		ontake,
		onclose
	}: {
		numbers: ManagedNumber[];
		teams: Content['teams'];
		/** Whether the queue is giving numbers. */
		isOpen: boolean;
		allowsMultiple: boolean;
		isOff: boolean;
		/** How the last one went. */
		said: { kind: 'info' | 'danger'; text: string } | null;
		ontake: (car: number, open: { number: number; seen: number }[]) => Promise<boolean>;
		onclose: () => void;
	} = $props();

	let typed = $state('');
	const car = $derived(wholeNumber(typed, 6));
	const team = $derived(teams.find((one) => one.car === car) ?? null);
	const open = $derived(numbers.filter((number) => number.car === car && isOpenStatus(number.status)));

	const about = $derived.by(() => {
		if (!isOpen) return 'A fila está fechada: ninguém pode tirar senha.';
		if (typed.trim() === '') return said?.text ?? '';
		if (team === null) return 'Este carro não é deste evento.';
		if (open.length > 0) return `${team.team}: já está na fila com a senha ${open.map(({ number }) => number).join(' e a ')}.`;
		return team.team;
	});
	const mayTake = $derived(isOpen && !isOff && team !== null && (open.length === 0 || allowsMultiple));

	async function take(event: SubmitEvent) {
		event.preventDefault();
		if (!mayTake || car === null) return;
		if (await ontake(car, open.map(({ number, seen }) => ({ number, seen })))) typed = '';
	}
</script>

<form onsubmit={take}>
	<label for="take-car">Número do carro</label>
	<input id="take-car" bind:value={typed} inputmode="numeric" autocomplete="off" maxlength="6" />
	<p role="status" class={typed.trim() === '' ? said?.kind : ''}>{about}</p>
	<button type="submit" class="button primary" disabled={!mayTake}>Tirar senha</button>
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
		height: 56px;
		padding: 0 var(--space-3);
		border: 1px solid var(--line-strong);
		border-radius: var(--radius-control);
		background: var(--surface-sunken);
		color: var(--ink);
		font: 700 28px/32px var(--font-display);
	}
	p {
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
