<!--
	Chooses the event, from a panel that lists the events under their years,
	newest first (PickerSheet).
-->
<script lang="ts">
	import type { EventMenuYear } from '#lib/screens/resultados/eventsMenu.ts';
	import type { ListGroup } from '#lib/components/GroupedList.svelte';
	import PickerSheet from '#lib/components/PickerSheet.svelte';

	let {
		years,
		selectedEventId
	}: {
		/** Null while the list of events is loading (or could not be loaded). */
		years: EventMenuYear[] | null;
		selectedEventId: string | null;
	} = $props();

	/** The years as groups of the list: the year is the title, its events the entries. */
	const groups = $derived<ListGroup[] | null>(
		years?.map((year) => ({
			title: String(year.year),
			entries: year.entries.map((entry) => ({ value: entry.eventId, label: entry.label }))
		})) ?? null
	);

	/** Text for the button, such as "2026 Etapa Sul". */
	const selectedLabel = $derived.by(() => {
		for (const year of years ?? []) {
			const entry = year.entries.find((candidate) => candidate.eventId === selectedEventId);
			if (entry) return `${year.year} ${entry.label}`;
		}
		// An event opened by its address that the list does not have, or a
		// list still loading: show the event's code.
		return selectedEventId ?? (years === null ? 'Carregando' : 'Nenhum evento');
	});
</script>

<PickerSheet
	name="event"
	label="Evento"
	{selectedLabel}
	{groups}
	selectedValue={selectedEventId}
	addressFor={(eventId) => `?evt=${eventId}`}
/>
