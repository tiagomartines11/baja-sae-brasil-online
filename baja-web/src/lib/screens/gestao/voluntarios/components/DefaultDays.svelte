<!-- Where whoever has nothing specific goes, on each day of the round. It is optional, and moves nobody. -->
<script lang="ts">
	import ConfirmDialog from '#lib/components/ConfirmDialog.svelte';
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';
	import { session } from '#lib/session/session.svelte.ts';
	import { defaultLine, earlierLine, UNDOES_APPROVAL, type RoundSettings } from '../rounds.ts';
	import { API } from '../words.ts';

	let { program, settings, onsaved }: { program: string; settings: RoundSettings; onsaved: (answer: RoundSettings) => void } = $props();
	let editing = $state.raw<RoundSettings['default_days'][number] | null>(null);
	let activity = $state<number | null>(null);
	let limit = $state<number | null>(null);

	function open(day: RoundSettings['default_days'][number]) {
		activity = day.current?.activity ?? null;
		limit = day.current?.limit ?? null;
		editing = day;
	}

	async function save() {
		if (editing === null) return;
		onsaved(await session.send<RoundSettings>('POST', `${API}/round/default-activity?prog=${program}`, { round: settings.id, day: editing.day, seen: editing.current, activity, limit: activity === null ? null : (limit ?? null) }));
	}
</script>

<section aria-labelledby="default-days">
	<h2 id="default-days">Atividade padrão de cada dia</h2>
	<p class="muted">Para onde vai quem for escolhido e não tiver um lugar específico naquele dia. Não conta como vaga da demanda, e é opcional.</p>
	{#if settings.hours === null}<p>Informe antes as horas de um dia normal: são as da atividade padrão.</p>{/if}
	<ul>
		{#each settings.default_days as day (day.day)}
			{@const earlier = earlierLine(day.earlier)}
			<li>
				<strong>{dayLabel(day.day)}</strong>
				<span class="now">{defaultLine(day)}{#if earlier !== null}<small>{earlier}</small>{/if}</span>
				{#if settings.hours !== null}<button type="button" class="button" aria-label="Mudar a atividade padrão: {dayLabel(day.day)}" onclick={() => open(day)}>Mudar</button>{/if}
			</li>
		{/each}
	</ul>
</section>

{#if editing !== null}
	<ConfirmDialog title="Atividade padrão: {dayLabel(editing.day)}" confirmLabel="Salvar" confirm={save} onclose={() => (editing = null)}>
		<label>
			<span>Atividade</span>
			<select class="input" bind:value={activity}>
				<option value={null}>Nenhuma</option>
				{#each settings.activities as { id, name, level } (id)}<option value={id}>{'\u00a0\u00a0\u00a0'.repeat(level)}{name}</option>{/each}
			</select>
		</label>
		<label>
			<span>Máximo de pessoas (deixe vazio se não houver)</span>
			<input class="input" type="number" inputmode="numeric" min="1" disabled={activity === null} bind:value={limit} />
		</label>
		<p>Ninguém muda de lugar por causa disto.</p>
		{#if settings.has_approval}<p>{UNDOES_APPROVAL}</p>{/if}
	</ConfirmDialog>
{/if}

<style>
	section {
		max-width: 760px;
		margin-bottom: var(--space-8);
	}
	h2 {
		font: 600 18px/28px var(--font-data);
	}
	ul {
		margin: var(--space-3) 0 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		grid-template-columns: 96px 1fr auto;
		/* From the top, with room for a second line: a longer answer after saving moves nothing. */
		align-items: start;
		gap: var(--space-3);
		min-height: 80px;
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
		line-height: 24px;
	}
	strong,
	.now {
		padding-top: 12px; /* the first line beside the middle of the button */
	}
	.now {
		overflow-wrap: anywhere;
	}
	small {
		display: block;
		font-size: 15px;
	}
	.muted,
	small {
		color: var(--ink-muted);
	}
	input:disabled {
		opacity: 0.5;
	}
	label {
		display: grid;
		gap: var(--space-1);
		margin-bottom: var(--space-3);
	}
</style>
