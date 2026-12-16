/**
 * Shared Playwright helper for the CookieConsent first-level dialog.
 *
 * Unrelated wiki UX suites start with a fresh browser context, so the
 * CookieConsent dialog pops up on the first page load and would intercept
 * their clicks. Dismiss it once (Accept all — the first primary action,
 * language-independent) and the dismissed cookie keeps it away for the rest
 * of the context.
 */
export async function dismissCookieNotice( page, timeout = 6000 ) {
	const dialog = page.locator( '.cookie-consent-simple-dialog' );
	try {
		await dialog.waitFor( { state: 'visible', timeout } );
	} catch ( e ) {
		return false;
	}
	const acceptLabel = await page.evaluate( () => {
		return ( window.mw && mw.msg ) ? mw.msg( 'cookieconsent-accept-all' ) : 'Accept all cookies';
	} );
	const named = dialog
		.locator( 'button, a.oo-ui-buttonElement-button, span.oo-ui-buttonElement-button' )
		.filter( { hasText: acceptLabel } ).first();
	const anyButton = dialog.locator( 'button, .oo-ui-buttonElement-button' ).first();
	const button = ( await named.count() ) ? named : anyButton;
	if ( !( await button.count() ) ) {
		return false;
	}
	const nav = page.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 30000 } ).catch( () => null );
	await button.click();
	await nav;
	return true;
}
