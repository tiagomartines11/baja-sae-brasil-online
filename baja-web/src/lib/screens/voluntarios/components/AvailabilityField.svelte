<!--
	"Quando você pode trabalhar?", day by day. Touch a day and it is yours for
	the whole day; what can be changed about it opens under it. The rules are in
	availability.ts.
-->
<script lang="ts">
	import { DAY_PARTS, newDay, type DayPlan } from '../availability.ts';
	import { dayLabel } from '../dates.ts';

	let {
		id,
		days,
		value,
		onchange
	}: {
		/** The question's, to name the fields. */
		id: string;
		/** Every day of the event. */
		days: string[];
		value: DayPlan[];
		onchange: (value: DayPlan[]) => void;
	} = $props();

	const isWholeEvent = $derived(value.length === days.length && value.every((plan) => plan.part === 'all' && plan.except.length === 0));

	function toggle(day: string, isOn: boolean) {
		onchange(isOn ? [...value, newDay(day)].sort((a, b) => (a.day < b.day ? -1 : 1)) : value.filter((plan) => plan.day !== day));
	}
	/** A changed copy, so that whoever saves sees a new value. */
	function change(plan: DayPlan, changes: Partial<DayPlan>) {
		onchange(value.map((other) => (other.day === plan.day ? { ...other, ...changes } : other)));
	}
	function changeExcept(plan: DayPlan, index: number, changes: { from?: string; to?: string }) {
		change(plan, { except: plan.except.map((hours, i) => (i === index ? { ...hours, ...changes } : hours)) });
	}
</script>

<button type="button" class="button" aria-pressed={isWholeEvent} onclick={() => onchange(days.map(newDay))}>Posso todos os dias, o dia todo</button>

{#each days as day (day)}
	{@const plan = value.find((candidate) => candidate.day === day)}
	{@const name = dayLabel(day)}
	<div class="day" class:on={plan !== undefined}>
		<label class="choice">
			<input type="checkbox" checked={plan !== undefined} onchange={(event) => toggle(day, event.currentTarget.checked)} />
			{name}
		</label>
		{#if plan}
			<div class="details" role="group" aria-label={name}>
				<div class="parts" role="radiogroup" aria-label="Que parte do dia">
					{#each DAY_PARTS as { part, label } (part)}
						<label class="choice">
							<input type="radio" name="{id}-{day}" value={part} checked={plan.part === part} onchange={() => change(plan, { part })} />
							{label}
						</label>
					{/each}
				</div>

				{#if plan.part === 'other'}
					<div class="hours">
						<label>Das <input class="input" type="time" value={plan.from} oninput={(event) => change(plan, { from: event.currentTarget.value })} /></label>
						<label>às <input class="input" type="time" value={plan.to} oninput={(event) => change(plan, { to: event.currentTarget.value })} /></label>
					</div>
				{/if}

				{#each plan.except as hours, index (index)}
					<div class="hours" role="group" aria-label="Não posso">
						<span>Não posso</span>
						<label>das <input class="input" type="time" value={hours.from} oninput={(event) => changeExcept(plan, index, { from: event.currentTarget.value })} /></label>
						<label>às <input class="input" type="time" value={hours.to} oninput={(event) => changeExcept(plan, index, { to: event.currentTarget.value })} /></label>
						<button type="button" class="as-link" onclick={() => change(plan, { except: plan.except.filter((_, i) => i !== index) })}>Tirar</button>
					</div>
				{/each}
				<button type="button" class="as-link" onclick={() => change(plan, { except: [...plan.except, { from: '', to: '' }] })}>Menos um horário em que não posso</button>

				<label class="note">
					Observação (opcional)
					<input class="input" type="text" maxlength="200" value={plan.note} oninput={(event) => change(plan, { note: event.currentTarget.value })} />
				</label>
			</div>
		{/if}
	</div>
{/each}

<style>
	.day {
		margin-top: var(--space-2);
	}
	.day.on {
		border: 1px solid var(--line);
		border-radius: var(--radius-control);
	}
	/* The frame above is 1px wide: without this, touching a day would move its text. */
	.day.on > .choice {
		margin: -1px;
	}
	.details {
		display: grid;
		gap: var(--space-3);
		padding: var(--space-3);
	}
	.parts {
		display: grid;
		grid-template-columns: 1fr 1fr;
		gap: var(--space-2);
	}
	.hours {
		display: flex;
		flex-wrap: wrap;
		align-items: center;
		gap: var(--space-2) var(--space-3);
	}
	.hours > span {
		flex-basis: 100%;
	}
	.hours label {
		display: flex;
		align-items: center;
		gap: var(--space-2);
	}
	.hours .input {
		width: 120px;
	}
	.note {
		display: grid;
		gap: var(--space-1);
		color: var(--ink-muted);
	}
	@media (min-width: 600px) {
		.parts {
			grid-template-columns: repeat(4, 1fr);
		}
		.hours > span {
			flex-basis: auto;
		}
	}
</style>
