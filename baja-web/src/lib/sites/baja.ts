/** Baja SAE BRASIL: app.<domain>. What each setting means: settings.ts. */
import type { SiteSettings } from './settings.ts';

export const site: SiteSettings = {
	id: 'baja',
	name: 'Baja SAE BRASIL',
	shortName: 'Baja',
	program: 'BAJA',
	pages: 'app',
	resultsPath: '/resultados',
	queuePath: '/fila',
	sections: [
		{ label: 'Início', address: '/' },
		{ label: 'Resultados', address: '/resultados' },
		{ label: 'Voluntários', address: '/voluntarios' },
		{ label: 'Fórum', address: { siblingSite: 'forum' } },
		{ label: 'Certificados', address: { siblingSite: 'certificado' } }
	],
	menuLinks: [
		{ label: 'Evento', address: '/evento' },
		{ label: 'Filas', address: '/filas' },
		{ label: 'Notificações', address: '/notificacoes' },
		{ label: 'Relógio Oficial', address: '/relogio' },
		{ label: 'Equipes', address: '/equipes' }
	],
	productionDomain: 'bajasaebrasil.net',

	look: 'baja',
	// The colour logo's dark blue lettering disappears on a dark bar.
	logo: { dark: '/img/logo-baja-branca.png', light: '/img/logo-baja-cor.png', width: 63 },
	defaultTheme: 'system',

	fallbackEventId: '26BR',
	regionalStages: ['Sudeste', 'Nordeste', 'Sul'],
	overallEndings: ['GER'],
	otherSites: { FORMULA: { name: 'Fórmula SAE BRASIL', address: '/ir/formula' } },
	refusesOtherPrograms: false,

	demonstration: null
};
