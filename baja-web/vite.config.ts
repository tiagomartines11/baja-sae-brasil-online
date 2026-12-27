import { defineConfig } from 'vitest/config';
import adapter from '@sveltejs/adapter-static';
import { sveltekit } from '@sveltejs/kit/vite';

/**
 * Where `npm run dev` gets results from. In every real environment the app and
 * the API share a host; here Vite stands in for nginx and passes
 * /api/resultados/... on to this address. The public API by default (it only
 * reads public data); `npm run dev:mock` uses the invented events instead.
 */
const RESULTS_API = process.env.RESULTS_API ?? 'https://api.bajasaebrasil.net';

export default defineConfig({
	plugins: [
		sveltekit({
			compilerOptions: {
				// The current Svelte 5 syntax ("runes") everywhere, except in libraries.
				runes: ({ filename }) => (filename.split(/[/\\]/).includes('node_modules') ? undefined : true)
			},
			// 404.html is what nginx shows for an address that does not exist
			// (src/routes/+error.svelte draws it).
			adapter: adapter({ fallback: '404.html' }),
			// Registered by the score screens, for themselves only (offline.ts).
			serviceWorker: { register: false }
		})
	],
	server: {
		proxy: {
			'/api/resultados': {
				target: RESULTS_API,
				changeOrigin: true,
				rewrite: (path) => path.replace(/^\/api/, '')
			}
		}
	},
	test: {
		expect: { requireAssertions: true },
		environment: 'node',
		include: ['src/**/*.spec.ts', 'tools/**/*.spec.ts']
	}
});
