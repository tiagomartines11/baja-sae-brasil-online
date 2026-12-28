import { defineConfig } from 'vitest/config';
import adapter from '@sveltejs/adapter-static';
import { sveltekit } from '@sveltejs/kit/vite';
import { fileURLToPath } from 'node:url';
import { prepareSite, siteNamed } from './tools/prepareSite.ts';

/** Which site to build or to run: SITE=formula npm run dev. Its settings are in src/lib/sites/. */
const site = siteNamed(process.env.SITE ?? 'baja');
const inSites = (file: string) => fileURLToPath(new URL(`./src/lib/sites/${file}`, import.meta.url));

/**
 * Where `npm run dev` gets results from. In every real environment the app and
 * the API share a host; here Vite stands in for nginx and passes
 * /api/resultados/... on to this address. The public API by default (it only
 * reads public data); `npm run dev:mock` uses the invented events instead.
 */
const RESULTS_API = process.env.RESULTS_API ?? 'https://api.bajasaebrasil.net';

export default defineConfig({
	resolve: {
		alias: [
			{ find: /^#site$/, replacement: inSites(`${site.id}.ts`) },
			{ find: /^#site\/look\.css$/, replacement: inSites(`looks/${site.look}.css`) }
		]
	},
	plugins: [
		sveltekit({
			compilerOptions: {
				// The current Svelte 5 syntax ("runes") everywhere, except in libraries.
				runes: ({ filename }) => (filename.split(/[/\\]/).includes('node_modules') ? undefined : true)
			},
			files: {
				...prepareSite(site),
				routes: site.pages === 'app' ? 'src/routes' : `src/routes-${site.pages}`,
				// Opens the score screens without signal. A site without them has no such folder, so it gets none.
				serviceWorker: site.pages === 'app' ? 'src/service-worker' : `src/service-worker-${site.pages}`
			},
			// A folder for each site: building one does not touch what the other's `npm run dev` is using.
			outDir: site.id === 'baja' ? '.svelte-kit' : `.svelte-kit-${site.id}`,
			// 404.html is what nginx shows for an address that does not exist
			// (src/routes/+error.svelte draws it).
			adapter: adapter({ pages: `build/${site.id}`, fallback: '404.html' }),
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
