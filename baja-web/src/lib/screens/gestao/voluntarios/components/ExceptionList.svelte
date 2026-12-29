<!-- The people HR let into an event that is not for them. One more is let in on their own record. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { HeldHeight } from '#lib/screens/perfil/heldHeight.svelte.ts';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { API, registrationAddress, type EventExceptions, type ManagedEvent, type ManagedProgram } from '../words.ts';

	type Exception = EventExceptions['exceptions'][number];
	let {
		program,
		event,
		exceptions,
		onchanged
	}: { program: ManagedProgram; event: ManagedEvent; exceptions: Exception[]; onchanged: (answer: EventExceptions) => void } = $props();

	const box = new HeldHeight();
	let removing = $state.raw<Exception | null>(null);

	async function remove() {
		const answer = await session.send<EventExceptions>('POST', `${API}/event/exceptions/remove?prog=${program.id}`, { event: event.id, id: removing?.registration_id });
		box.beforeChange();
		onchanged(answer);
	}
</script>

<section aria-labelledby="exceptions" bind:this={box.element} style:min-height={box.style}>
	<h2 id="exceptions">Exceções de público</h2>
	<p class="muted">Pessoas de outro público que podem se inscrever. Para incluir alguém, abra o cadastro da pessoa.</p>
	{#key exceptions}
		<ul>
			{#each exceptions as exception, index (index)}
				<li>
					{#if exception.registration_id === null}<strong>{exception.name}</strong>{:else}<a href={registrationAddress(program.id, exception.registration_id)}>{exception.name}</a>{/if}
					<span>{exception.reason}</span>
					<span class="muted">{momentLabel(exception.at)}</span>
					{#if exception.registration_id !== null}
						<button type="button" class="as-link" onclick={() => (removing = exception)}>Tirar<span class="visually-hidden"> a exceção de {exception.name}</span></button>
					{/if}
				</li>
			{:else}
				<li>Ninguém.</li>
			{/each}
		</ul>
	{/key}
</section>

{#if removing !== null}
	<ConfirmDialog title="Tirar a exceção de {removing.name}?" confirmLabel="Tirar" confirm={remove} onclose={() => (removing = null)}>
		<p>Se a pessoa já se inscreveu, a inscrição continua.</p>
	</ConfirmDialog>
{/if}

<style>
	section {
		margin-top: var(--space-8);
	}
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	.muted {
		color: var(--ink-muted);
	}
	ul {
		max-width: 720px;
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
</style>
