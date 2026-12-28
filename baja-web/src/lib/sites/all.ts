/** Every site there is. Only for the build and the tests: pages use '#site'. */
import { site as baja } from './baja.ts';
import { site as formula } from './formula.ts';
import type { SiteSettings } from './settings.ts';

export const SITES: SiteSettings[] = [baja, formula];
