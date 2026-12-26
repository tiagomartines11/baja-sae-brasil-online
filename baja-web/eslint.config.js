/**
 * The lint rules. `npm run lint` fails on any of them; CI runs it.
 *
 * Besides the usual mistakes, they keep one way of writing Svelte: the current
 * one ("Svelte 5 runes"). Much of what the internet shows is the older syntax,
 * and mixing both makes the code hard to learn from. The older forms refused:
 *
 *   old                          now
 *   export let name              let { name } = $props()
 *   $: double = n * 2            const double = $derived(n * 2)
 *   on:click={...}               onclick={...}
 *   <slot />                     {@render children()}
 *   createEventDispatcher()      a function passed as a prop
 *   writable() from svelte/store $state in a .svelte.ts file
 *
 * tools/lint.spec.ts checks that each old form really is refused.
 */
import js from '@eslint/js';
import svelte from 'eslint-plugin-svelte';
import globals from 'globals';
import ts from 'typescript-eslint';

export default ts.config(
	{ ignores: ['.svelte-kit*/', '.site/', 'build/', 'csp/', 'playwright-report/', 'test-results/', 'static*/'] },
	js.configs.recommended,
	...ts.configs.recommended,
	...svelte.configs.recommended,
	{
		languageOptions: { globals: { ...globals.browser, ...globals.node } },
		linterOptions: { reportUnusedDisableDirectives: 'error' },
		rules: {
			// TypeScript itself reports unknown names, and knows more of them.
			'no-undef': 'off',
			'@typescript-eslint/no-unused-vars': ['error', { argsIgnorePattern: '^_', varsIgnorePattern: '^_' }],
			'no-restricted-imports': [
				'error',
				{
					paths: [
						{ name: 'svelte/store', message: 'Use $state in a .svelte.ts file.' },
						{ name: 'svelte/legacy', message: 'Use the Svelte 5 syntax.' },
						{ name: 'svelte', importNames: ['createEventDispatcher'], message: 'Pass a function as a prop.' }
					]
				}
			]
		}
	},
	{
		files: ['**/*.svelte', '**/*.svelte.ts'],
		languageOptions: { parserOptions: { parser: ts.parser } },
		// The app sits at the root of its host, so plain addresses are right.
		rules: { 'svelte/no-navigation-without-resolve': 'off' }
	},
	{
		files: ['**/*.svelte'],
		rules: {
			// Everything the Svelte compiler warns about, old syntax included.
			'svelte/valid-compile': 'error',
			// The old forms the compiler accepts without a warning.
			'no-restricted-syntax': [
				'error',
				{
					selector: 'ExportNamedDeclaration > VariableDeclaration[kind="let"]',
					message: 'Svelte 5: use let { name } = $props().'
				},
				{ selector: 'SvelteDirective[kind="EventHandler"]', message: 'Svelte 5: write onclick, not on:click.' },
				{ selector: 'SvelteElement[name.name="slot"]', message: 'Svelte 5: use {@render children()}.' }
			],
			// API text is never inserted as HTML.
			'svelte/no-at-html-tags': 'error'
		}
	}
);
