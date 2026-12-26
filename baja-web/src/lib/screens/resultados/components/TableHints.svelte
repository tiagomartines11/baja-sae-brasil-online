<!--
	Two short tips shown above a table:
	 - a team can be pressed to see all of its results;
	 - the table can be slid sideways (only said when it does not fit).

	The tips always take the same height, said or not, so the table under
	them never moves. Below 960px each tip has a line of its own; from 960px
	up they share one line.
-->
<script lang="ts">
	let {
		scrollsSideways = false,
		isPlaceholder = false
	}: {
		/** True when the table under these tips is wider than the screen. */
		scrollsSideways?: boolean;
		/** True while the table is still loading: keeps the space, says nothing. */
		isPlaceholder?: boolean;
	} = $props();
</script>

<p class="hints" class:placeholder={isPlaceholder} aria-hidden={isPlaceholder}>
	<span class="tip">Clique em uma equipe para ver todos os seus resultados.</span>
	<!-- Hidden with "visibility" so that it keeps its space when not needed. -->
	<span class="tip" class:unneeded={!scrollsSideways} aria-hidden={!scrollsSideways}>
		Deslize a tabela para o lado para ver mais colunas.
	</span>
</p>

<style>
	.hints {
		margin: 0 0 var(--space-2);
		color: var(--ink-muted);
		font: 400 13px/20px var(--font-body);
	}
	.tip {
		display: block;
		/* One line each, always: a tip that wrapped would push the table down. */
		height: 20px;
		overflow: hidden;
		white-space: nowrap;
		text-overflow: ellipsis;
	}
	.placeholder,
	.unneeded {
		visibility: hidden;
	}
	@media (min-width: 960px) {
		.tip {
			display: inline;
		}
		.hints {
			height: 20px;
			overflow: hidden;
			white-space: nowrap;
		}
	}
</style>
