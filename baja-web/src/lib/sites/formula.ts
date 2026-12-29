/** Fórmula SAE BRASIL: FORMULA_RESULTS_DOMAIN. What each setting means: settings.ts. */
import type { SiteSettings } from './settings.ts';

export const site: SiteSettings = {
	id: 'formula',
	name: 'Fórmula SAE BRASIL',
	shortName: 'Fórmula',
	program: 'FORMULA',
	pages: 'results',
	resultsPath: '/',
	queuePath: '/ir/fila',
	sections: [
		{ label: 'Resultados', address: '/' },
		// Its forum has an address of another shape in each environment, so nginx sends the visitor there.
		{ label: 'Fórum', address: '/ir/forum' }
	],
	menuLinks: [
		{ label: 'Evento', address: '/evento' },
		{ label: 'Relógio Oficial', address: '/relogio' }
	],
	productionDomain: 'fsaebrasil.net',

	look: 'ciano',
	// The same file in both themes, white background included: it shows as a
	// white box on a dark bar. When there is an official white version, name it
	// in "dark" and set defaultTheme to "system".
	logo: { dark: '/img/logo-formula.svg', light: '/img/logo-formula.svg', width: 130 },
	defaultTheme: 'light',

	fallbackEventId: '26FO',
	regionalStages: [],
	// Combustion, electric.
	overallEndings: ['GEC', 'GEE'],
	otherSites: { BAJA: { name: 'Baja SAE BRASIL', address: '/ir/baja' } },
	refusesOtherPrograms: true,

	demonstration: { label: 'Demonstração', text: 'Os resultados oficiais são os publicados pela SAE BRASIL.' }
};
