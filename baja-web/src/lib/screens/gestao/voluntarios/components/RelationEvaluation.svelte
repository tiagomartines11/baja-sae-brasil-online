<!-- What HR decided about a relation with a team: result, restrictions, reason, who and when. -->
<script lang="ts">
	import StatusFlag from '#lib/components/StatusFlag.svelte';
	import { momentLabel } from '#lib/screens/voluntarios/dates.ts';
	import { RELATION, type RelationEvaluation } from '../words.ts';

	let { evaluation }: { evaluation: RelationEvaluation } = $props();
</script>

<StatusFlag kind={RELATION[evaluation.result].flag} text={RELATION[evaluation.result].text} />
{#if evaluation.teams.length > 0}<p>Fica fora de tudo que envolva: {evaluation.teams.join('; ')}</p>{/if}
{#if evaluation.activities.length > 0}<p>Não pode atuar em: {evaluation.activities.join('; ')}</p>{/if}
{#if evaluation.reason !== null}<p>Motivo: {evaluation.reason}</p>{/if}
<p class="by">Avaliado {evaluation.by === null ? '' : `por ${evaluation.by} `}em {momentLabel(evaluation.at)}</p>

<style>
	p {
		overflow-wrap: anywhere;
		white-space: pre-line;
	}
	.by {
		color: var(--ink-muted);
	}
</style>
