<!-- The name of an area beside its colour. The colour is never alone: see --area-1 in base.css. -->
<script lang="ts">
	import type { Area } from '../map.ts';

	let { area }: { area: Pick<Area, 'name' | 'colour'> } = $props();
</script>

<span><i style:background="var(--area-{area.colour})" aria-hidden="true"></i>{area.name}</span>

<style>
	span {
		display: inline-flex;
		align-items: center;
		gap: var(--space-2);
		min-width: 0;
	}
	i {
		flex: none;
		width: 12px;
		height: 12px;
		border-radius: var(--radius-plate);
	}
</style>
