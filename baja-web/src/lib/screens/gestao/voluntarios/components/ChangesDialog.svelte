<!-- Everything that happened to somebody in a round, the newest first. Only to read. -->
<script lang="ts">
	import type { components } from '#lib/api/app-api.d.ts';
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { loadScreen } from '#lib/session/loadScreen.svelte.ts';
	import { changeOf, type RoundCandidate } from '../waitlist.ts';
	import { API, PART_STATE } from '../words.ts';

	type Change = { from: components['schemas']['InternalState'] | null; to: components['schemas']['InternalState']; origin: 'pessoa' | 'rh' | 'selecao'; reason: string | null; by: string | null; at: string };
	let { program, round, person, onclose }: { program: string; round: number; person: RoundCandidate; onclose: () => void } = $props();
	const screen = loadScreen<{ changes: Change[] }>(() => `${API}/round/people/changes?prog=${program}&round=${round}&person=${person.id}`);
</script>

<ConfirmDialog title="O que já aconteceu com {person.name}" cancelLabel="Fechar" {onclose}>
	<!-- As tall while it loads, and a long one scrolls inside: the button stays under the finger. -->
	<div class="changes" aria-busy={screen.data === null && screen.error === null}>
		{#if screen.error !== null}
			<p>{screen.error.message}</p>
		{:else if screen.data !== null}
			<ul>
				{#each screen.data.changes.toReversed() as change, index (index)}
					<li><strong>{momentLabel(change.at)}</strong> {changeOf(change, PART_STATE)}{#if change.reason !== null}<span>{change.reason}</span>{/if}</li>
				{:else}
					<li>Só a inscrição.</li>
				{/each}
			</ul>
		{/if}
	</div>
</ConfirmDialog>

<style>
	.changes {
		height: 260px;
		overflow-y: auto;
	}
	ul {
		margin: 0;
		padding: 0;
		list-style: none;
	}
	li {
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	span {
		display: block;
		color: var(--ink-muted);
	}
</style>
