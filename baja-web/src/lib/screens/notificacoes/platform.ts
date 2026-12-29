/**
 * Which browser this is, only to choose the instructions. A wrong guess shows
 * the steps of another browser, and breaks nothing.
 */
export interface BrowserFacts {
	userAgent: string;
	/** navigator.maxTouchPoints: an iPad says it is a Mac, but a Mac has no touch screen. */
	touchPoints: number;
	/** Opened by the icon on the Home Screen, not in a tab. */
	isStandalone: boolean;
}

export const readBrowserFacts = (): BrowserFacts => ({
	userAgent: navigator.userAgent,
	touchPoints: navigator.maxTouchPoints,
	isStandalone: matchMedia('(display-mode: standalone)').matches || (navigator as { standalone?: boolean }).standalone === true
});

export const isAppleMobile = ({ userAgent, touchPoints }: BrowserFacts): boolean =>
	/iPhone|iPad|iPod/.test(userAgent) || (/Macintosh/.test(userAgent) && touchPoints > 1);

/** Apple gives notifications only to a site opened by its icon on the Home Screen. */
export const needsHomeScreen = (facts: BrowserFacts): boolean => isAppleMobile(facts) && !facts.isStandalone;

/** How to allow them again. The page cannot ask any more: only the person can undo it. */
export function unblockSteps(facts: BrowserFacts): string[] {
	const { userAgent } = facts;
	const thenHere = 'Volte a esta página e toque em “Já liberei”.';
	if (isAppleMobile(facts)) return ['Abra os Ajustes do aparelho e toque em Notificações.', 'Toque no nome deste site e ligue “Permitir Notificações”.', thenHere];
	if (/Android/.test(userAgent)) {
		return [
			'Toque no ícone à esquerda do endereço do site e abra as permissões.',
			'Em Notificações, escolha Permitir.',
			'Se ela não aparecer, abra as Configurações do aparelho, Apps, o seu navegador, Notificações, e permita.',
			thenHere
		];
	}
	if (/Firefox\//.test(userAgent)) return ['Clique no ícone à esquerda do endereço do site.', 'Apague o bloqueio de “Enviar notificações”.', thenHere];
	if (/Safari\//.test(userAgent) && !/Chrome\/|Chromium\//.test(userAgent)) {
		return ['No menu Safari, abra Ajustes, Sites, Notificações.', 'Ao lado deste site, escolha Permitir.', thenHere];
	}
	return ['Clique no ícone à esquerda do endereço do site.', 'Em Notificações, escolha Permitir.', thenHere];
}
