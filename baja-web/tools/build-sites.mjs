/**
 * Builds every site: `npm run build`.
 *
 *   build/<site>/        its files
 *   csp/00-sites.conf    what the web server must know about each one
 *
 * One after the other: Vite refuses two builds of the same folder at once.
 */
import { spawnSync } from 'node:child_process';
import { rmSync } from 'node:fs';
import { SITES } from '../src/lib/sites/all.ts';
import { writeServerConfig } from './write-server-config.mjs';

for (const folder of ['build', 'csp', '.site']) rmSync(folder, { recursive: true, force: true });

for (const { id } of SITES) {
	console.log(`\n===== ${id} =====`);
	const vite = spawnSync(process.execPath, ['node_modules/vite/bin/vite.js', 'build'], {
		env: { ...process.env, SITE: id },
		stdio: 'inherit'
	});
	if (vite.status !== 0) {
		console.error(`The build of "${id}" failed.`);
		process.exit(1);
	}
}
writeServerConfig(SITES);
