<!-- One date to choose, beside the one it had: "Fecham | era ter., 19/01 às 23:59 | [ ]". -->
<script lang="ts">
	import { dayLabel } from '#lib/screens/voluntarios/dates.ts';

	let {
		label,
		kind = 'date',
		before,
		value,
		hidesSame = false,
		onchange
	}: { label: string; kind?: 'date' | 'datetime-local'; /** "2027-01-19" or "2027-01-19T23:59". */ before: string | null; value: string; /** Says what it was only once it is another. */ hidesSame?: boolean; onchange: (typed: string) => void } = $props();

	const day = $derived(value === '' ? '' : dayLabel(value.slice(0, 10)).split(',')[0]);
	const was = $derived(hidesSame && value === (before ?? '') ? '' : before === null ? 'não tinha' : `era ${dayLabel(before.slice(0, 10))}${before.length > 10 && kind !== 'date' ? ` às ${before.slice(11)}` : ''}`);
</script>

<label>
	<span class="label">{label}</span>
	<span class="was">{was}</span>
	<span class="field"><input class="input" type={kind} max={kind === 'date' ? '9999-12-31' : '9999-12-31T23:59'} {value} oninput={(input) => onchange(input.currentTarget.value)} /><span class="day">{day}</span></span>
</label>

<style>
	label {
		display: grid;
		grid-template-columns: 1fr auto;
		align-items: center;
		gap: 0 var(--space-4);
		padding: var(--space-2) 0;
		border-bottom: 1px solid var(--line);
	}
	.was,
	.day {
		color: var(--ink-muted);
		font-size: 15px;
	}
	.field {
		display: grid;
		grid-column: 1 / -1;
		grid-template-columns: minmax(0, 240px) 40px;
		align-items: center;
		gap: var(--space-2);
	}
	@media (min-width: 700px) {
		label {
			grid-template-columns: 1fr 190px 290px;
		}
		.field {
			grid-column: auto;
		}
	}
</style>
