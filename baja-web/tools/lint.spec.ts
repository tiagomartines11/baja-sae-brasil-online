/*
 * Tests for the lint rules in eslint.config.js.
 *
 * The situation: the project allows only the current Svelte 5 syntax. A rule
 * that is switched off by accident says nothing, so nobody would notice the
 * old syntax coming back. Each test hands the linter a small piece of old
 * code and expects a complaint.
 */
import { ESLint } from 'eslint';
import { describe, expect, it } from 'vitest';

const linter = new ESLint();

async function problemsIn(code: string): Promise<string[]> {
	// The file does not exist: the name only tells the linter which rules apply.
	const [result] = await linter.lintText(code, { filePath: 'src/lib/components/Example.svelte' });
	return result.messages.filter((message) => message.severity === 2).map((message) => message.message);
}

const oldSyntax: Record<string, string> = {
	'export let': '<script lang="ts">\n\texport let name: string;\n</script>\n<p>{name}</p>',
	'$: (reactive line)': '<script lang="ts">\n\tlet n = $state(1);\n\t$: console.log(n);\n</script>\n<button onclick={() => n++}>{n}</button>',
	'on:click': '<button on:click={() => console.log(1)}>Salvar</button>',
	'<slot />': '<div><slot /></div>',
	createEventDispatcher: "<script lang=\"ts\">\n\timport { createEventDispatcher } from 'svelte';\n\tconst send = createEventDispatcher();\n</script>\n<button onclick={() => send('x')}>Salvar</button>",
	'svelte/store': "<script lang=\"ts\">\n\timport { writable } from 'svelte/store';\n\tconst n = writable(1);\n</script>\n<p>{$n}</p>",
	'{@html}': '<script lang="ts">\n\tlet { text }: { text: string } = $props();\n</script>\n{@html text}'
};

describe('the linter', () => {
	it.each(Object.entries(oldSyntax))('refuses %s', async (_name, code) => {
		expect(await problemsIn(code)).not.toEqual([]);
	}, 20_000);

	it('accepts the current syntax, so a complaint above is about the old form and nothing else', async () => {
		const code =
			'<script lang="ts">\n\tlet { name }: { name: string } = $props();\n\tlet n = $state(1);\n</script>\n<button onclick={() => n++}>{name} {n}</button>';
		expect(await problemsIn(code)).toEqual([]);
	}, 20_000);
});
