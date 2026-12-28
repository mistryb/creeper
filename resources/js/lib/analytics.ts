/**
 * Every custom event Creeper sends to Umami, so the dashboard's event names
 * live in one list rather than as loose strings across the pages.
 */
export type AnalyticsEvent =
    | 'github-clicked'
    | 'deploy-guide-opened'
    | 'trial-clicked'
    | 'login-opened'
    | 'deploy-prompt-copied'
    | 'login-code-requested'
    | 'signed-in'
    | 'company-created'
    | 'competitor-added'
    | 'competitors-discovered'
    | 'digest-requested'
    | 'api-key-added'
    | 'checkout-started'
    | 'plan-switched'
    | 'billing-portal-opened'
    /** A website was put in on the landing page and accepted. */
    | 'sample-creep-requested'
    /** Turned away by a limit; `limit` says which. */
    | 'sample-creep-limited'
    /** A run this visitor waited for finished; `seconds` is how long it
     * took and `waited` is that plus its time in the queue. */
    | 'sample-creep-completed'
    /** Both times are left out when the run died without finishing. */
    | 'sample-creep-failed'
    /** Read this far down: `percent` is '25', '50', '75' or '100', as text. */
    | 'sample-creep-read'
    /** Spent this long reading: `seconds` is '10' to '300', as text. */
    | 'sample-creep-read-time'
    | 'sample-creep-source-opened'
    /** Scrolled as far as the pitch at the end of the creep. */
    | 'sample-creep-offer-seen'
    /** `from` is `bar` for the button that follows the page, or `offer`. */
    | 'sample-creep-signup-clicked';

type AnalyticsData = Record<string, string | number | boolean>;

declare global {
    interface Window {
        umami?: {
            track: (event: string, data?: AnalyticsData) => void;
        };
    }
}

/**
 * Record a custom event in Umami. Does nothing when the tracking script is
 * not loaded — no UMAMI_WEBSITE_ID, or a blocker stripped it — so callers
 * never need to check first.
 *
 * Deliberately not done with `data-umami-event` attributes: on an internal
 * link Umami cancels the click and sets `location.href` itself, which turns
 * an Inertia visit into a full page load.
 */
export function trackEvent(event: AnalyticsEvent, data?: AnalyticsData): void {
    try {
        window.umami?.track(event, data);
    } catch {
        // Analytics must never break the page it is measuring.
    }
}

/**
 * Record an event that can only happen once to a thing, however often the page
 * is reloaded: a creep finishes once, and is read to the end once. Remembered
 * for the browser tab's lifetime.
 */
export function trackEventOnce(
    key: string,
    event: AnalyticsEvent,
    data?: AnalyticsData,
): void {
    const seen = `tracked:${event}:${key}`;

    try {
        if (sessionStorage.getItem(seen) !== null) {
            return;
        }

        sessionStorage.setItem(seen, '1');
    } catch {
        // No storage: better counted twice than not at all.
    }

    trackEvent(event, data);
}
