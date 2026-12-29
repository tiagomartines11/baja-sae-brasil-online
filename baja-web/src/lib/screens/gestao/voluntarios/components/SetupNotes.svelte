<!-- What is missing, or worth a look, before an event opens. Each line leads to where it is solved. -->
<script lang="ts">
	import { solvedAt, type SetupNote } from '../setup.ts';

	let { notes, program, event, onlink }: { notes: SetupNote[]; /** Its code. */ program: string; event: number; /** The event of the site is chosen right here. */ onlink: () => void } = $props();
	const page = (note: SetupNote) => solvedAt(note, program, event);
	const label = ({ about }: SetupNote) => (about === 'confirmation' ? 'Adicionar' : 'Resolver');
</script>

<ul>
	{#each notes as note, index (index)}
		{@const where = page(note)}
		<li>
			<span>{note.text}</span>
			{#if note.about === 'linked_event'}<button type="button" class="as-link" onclick={onlink}>Escolher<span class="visually-hidden"> o evento no site</span></button>
			{:else if where !== null}<a href={where}>{label(note)}<span class="visually-hidden">: {note.text}</span></a>
			{:else}<span class="file">Pelo arquivo do evento</span>{/if}
		</li>
	{/each}
</ul>

<style>
	ul {
		margin: var(--space-1) 0 0;
		padding: 0;
		list-style: none;
	}
	li {
		display: grid;
		grid-template-columns: 1fr auto;
		align-items: center;
		gap: var(--space-4);
		min-height: 44px;
		padding: var(--space-1) 0;
		border-top: 1px solid var(--line);
		overflow-wrap: anywhere;
	}
	a {
		display: inline-flex;
		align-items: center;
		min-height: 44px;
		color: var(--link);
	}
	.file {
		color: var(--ink-muted);
		font-size: 15px;
	}
</style>
