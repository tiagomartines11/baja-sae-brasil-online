<!--
	Each part of an event the person signed up for, and where they stand in it.
	Who got a place confirms it here, or says that they cannot go.
-->
<script lang="ts">
	import { ApiError } from '#lib/api/client.ts';
	import { activitiesPath, inShortText, isWaitingForThem } from '../activities.ts';
	import { hasPlace, partText, type SignupPart } from '../nextStep.ts';
	import ToDoList from './ToDoList.svelte';

	let { parts, event, onwithdraw, onconfirm }: {
		parts: SignupPart[];
		/** The code of the event. Given: what they still have to do is listed, with the way to it. */
		event?: string;
		onwithdraw?: (part: SignupPart) => void;
		/** Throws when it was not done. */
		onconfirm?: (part: SignupPart) => Promise<void>;
	} = $props();

	/** The height of each row when a button of it was pressed. It has less to say after that, and the next one must not jump up. */
	let held = $state<Record<string, number>>({});
	const rows: Record<string, HTMLElement> = {};
	/** The part being confirmed now. */
	let confirming = $state<string | null>(null);
	let failed = $state<{ code: string; message: string } | null>(null);

	function withdraw(part: SignupPart) {
		held[part.code] = rows[part.code].offsetHeight;
		onwithdraw?.(part);
	}

	async function confirm(part: SignupPart) {
		if (confirming !== null) return;
		confirming = part.code;
		failed = null;
		held[part.code] = rows[part.code].offsetHeight;
		try {
			await onconfirm?.(part);
			// The button is gone: whoever uses the keyboard or a screen reader goes on from the answer.
			rows[part.code]?.focus({ preventScroll: true });
		} catch (cause) {
			failed = { code: part.code, message: cause instanceof ApiError ? cause.message : 'Não deu certo. Tente de novo em instantes.' };
		} finally {
			confirming = null;
		}
	}
	const CAN_LEAVE = ['inscrito', 'selecionado', 'confirmado', 'lista_de_espera'];
</script>

<ul>
	{#each parts as part (part.code)}
		<li bind:this={rows[part.code]} tabindex="-1" style:min-height="{held[part.code] ?? 0}px">
			<div>
				<strong>{part.name}</strong>
				<span class="state" class:good={hasPlace(part)}>{part.label}</span>
				{#if partText(part) !== null}<p>{partText(part)}</p>{/if}
			</div>
			{#if onconfirm && part.confirm !== null && !isWaitingForThem(part.activities)}
				<div class="answer">
					<!-- aria-disabled, and not disabled: the button keeps the focus while it works. -->
					<button type="button" class="button primary" aria-disabled={confirming !== null} onclick={() => confirm(part)}>Confirmar que vou<span class="visually-hidden">: {part.name}</span></button>
					<button type="button" class="button" aria-disabled={confirming !== null} onclick={() => confirming === null && withdraw(part)}>Não vou poder ir<span class="visually-hidden">: {part.name}</span></button>
				</div>
				<!-- Always the same height, so that a message pushes nothing. -->
				<p class="error" role="alert">{failed?.code === part.code ? failed.message : ''}</p>
			{:else if onwithdraw && CAN_LEAVE.includes(part.state)}
				<button type="button" class="as-link" onclick={() => withdraw(part)}>
					{#if hasPlace(part)}Não vou poder ir<span class="visually-hidden">: {part.name}</span>{:else}Desistir<span class="visually-hidden"> de {part.name}</span>{/if}
				</button>
			{/if}
			{#if event !== undefined && part.activities !== null}
				<div class="activities">
					<p>{inShortText(part.activities)}</p>
					<a class="button" class:primary={isWaitingForThem(part.activities)} href={activitiesPath(event, part.code)}>Ver minhas atividades<span class="visually-hidden">: {part.name}</span></a>
				</div>
			{/if}
			{#if event !== undefined && part.to_do.length > 0}<ToDoList {event} {part} />{/if}
		</li>
	{/each}
</ul>

<style>
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: flex;
		flex-wrap: wrap;
		align-content: flex-start;
		justify-content: space-between;
		gap: 0 var(--space-4);
		padding: var(--space-3) 0;
		border-bottom: 1px solid var(--line);
	}
	li:focus {
		outline: none;
	}
	li > div:first-child {
		flex: 1;
		min-width: 0;
	}
	strong {
		display: block;
		font: 600 16px/22px var(--font-data);
	}
	.state {
		font: 600 16px/24px var(--font-data);
	}
	.good {
		color: var(--ok);
	}
	p {
		color: var(--ink-muted);
		font-size: 15px;
		line-height: 22px;
		overflow-wrap: anywhere;
	}
	.as-link {
		flex: none;
		align-self: flex-start;
	}
	.answer {
		display: flex;
		flex-wrap: wrap;
		gap: var(--space-3);
		width: 100%;
		margin-top: var(--space-3);
	}
	.answer .button {
		flex: 1 1 180px;
	}
	.activities {
		display: grid;
		gap: var(--space-2);
		width: 100%;
		margin-top: var(--space-3);
	}
	.activities .button {
		justify-self: start;
	}
	.error {
		width: 100%;
		min-height: 44px;
		padding-top: var(--space-2);
		color: var(--danger);
	}
	@media (min-width: 600px) {
		.answer .button {
			flex: none;
		}
		.error {
			min-height: 30px;
		}
	}
</style>
