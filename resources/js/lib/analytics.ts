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
    | 'billing-portal-opened';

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
