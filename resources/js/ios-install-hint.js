const dismissedKey = 'wasla-ios-install-hint-dismissed-at';
const hiddenForMs = 30 * 24 * 60 * 60 * 1000;

/** Only a real iPhone or iPad browser can add the site to the home screen; app web views have no "Safari/" in their name. */
export function canInstallOnIos(environment = globalThis) {
    const { navigator } = environment;
    const userAgent = navigator.userAgent || '';
    // An iPad introduces itself as a Mac, but no Mac has a touch screen.
    const isIos = /iPhone|iPad|iPod/.test(userAgent) || (/Macintosh/.test(userAgent) && navigator.maxTouchPoints > 1);
    const isInstalled = navigator.standalone === true || Boolean(environment.matchMedia?.('(display-mode: standalone)').matches);

    return isIos && /Safari\//.test(userAgent) && !isInstalled;
}

export function iosInstallHint(environment = globalThis) {
    return {
        visible: false,

        init() {
            this.visible = canInstallOnIos(environment) && !this.wasDismissedRecently();
        },

        wasDismissedRecently() {
            try {
                return Date.now() - Number(environment.localStorage.getItem(dismissedKey) || 0) < hiddenForMs;
            } catch (error) {
                return false;
            }
        },

        dismiss() {
            this.visible = false;
            try {
                environment.localStorage.setItem(dismissedKey, String(Date.now()));
            } catch (error) {
                // Private browsing may refuse storage; the hint then only stays hidden on this page.
            }
        },
    };
}

if (typeof window !== 'undefined') window.iosInstallHint = iosInstallHint;
