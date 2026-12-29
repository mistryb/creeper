import { useEffect } from 'react';
import type { RefObject } from 'react';
import { trackEventOnce } from '@/lib/analytics';

const DEPTHS = [25, 50, 75, 100];
const DURATIONS = [10, 30, 60, 120, 300];

/** Seconds without a scroll, a key or a pointer before nobody is reading. */
const IDLE_AFTER = 45;

/** Seconds already spent on a creep in this tab, before a reload or a reopen. */
function recallSeconds(key: string): number {
    try {
        return Number(sessionStorage.getItem(key)) || 0;
    } catch {
        return 0;
    }
}

function rememberSeconds(key: string, seconds: number): void {
    try {
        sessionStorage.setItem(key, String(seconds));
    } catch {
        // Without storage the count starts over, which is fine.
    }
}

/**
 * Tells Umami how much of a creep somebody read: how far down it they got, and
 * how long they spent on it.
 *
 * Both are sent as milestones passed on the way rather than as one total at
 * the end, because there is no reliable end — a phone kills a background tab
 * without telling it. Counting each milestone also draws the drop-off. They
 * go as text, because Umami counts how often each text value was sent but only
 * averages numbers, and an average milestone says nothing.
 *
 * Time only counts while the creep is on screen, the tab is in front and
 * somebody has touched the page lately, so an abandoned tab is not a reader.
 * It carries on from where it was when the creep is reopened or reloaded.
 */
export function useReadTracking(
    element: RefObject<HTMLElement | null>,
    creep: { id: string; website: string } | null,
): void {
    const id = creep?.id ?? null;
    const website = creep?.website ?? '';

    useEffect(() => {
        if (id === null) {
            return;
        }

        const spent = `read-seconds:${id}`;
        let seconds = recallSeconds(spent);
        let secondsThisTime = 0;
        let lastActive = Date.now();

        const isOnScreen = (box: DOMRect): boolean =>
            box.height > 0 && box.bottom > 0 && box.top < window.innerHeight;

        const measureDepth = (): void => {
            const box = element.current?.getBoundingClientRect();

            // Above the screen counts: a fast scroll can go from the middle to
            // past the end in one step, and that is still the end reached.
            if (
                !box ||
                box.height === 0 ||
                box.top >= window.innerHeight ||
                document.visibilityState !== 'visible'
            ) {
                return;
            }

            const percent = ((window.innerHeight - box.top) / box.height) * 100;

            for (const depth of DEPTHS) {
                // A hair of slack, so rounding never hides the last line.
                if (percent >= depth - 0.5) {
                    trackEventOnce(`${id}:${depth}`, 'sample-creep-read', {
                        website,
                        percent: String(depth),
                    });
                }
            }
        };

        const onActivity = (): void => {
            lastActive = Date.now();
        };

        const onScroll = (): void => {
            onActivity();
            measureDepth();
        };

        const timer = setInterval(() => {
            const box = element.current?.getBoundingClientRect();
            const isReading =
                box !== undefined &&
                isOnScreen(box) &&
                document.visibilityState === 'visible' &&
                Date.now() - lastActive < IDLE_AFTER * 1000;

            if (!isReading) {
                return;
            }

            seconds += 1;
            secondsThisTime += 1;
            rememberSeconds(spent, seconds);

            // What was on screen from the start counts once it has been
            // there long enough to look at.
            if (secondsThisTime === 3) {
                measureDepth();
            }

            if (DURATIONS.includes(seconds)) {
                trackEventOnce(`${id}:${seconds}`, 'sample-creep-read-time', {
                    website,
                    seconds: String(seconds),
                });
            }
        }, 1000);

        // Captured, because a creep scrolls inside its own screen and scroll
        // events do not bubble up out of one.
        const scrolling = { capture: true, passive: true };

        window.addEventListener('scroll', onScroll, scrolling);
        window.addEventListener('pointermove', onActivity, { passive: true });
        window.addEventListener('keydown', onActivity);

        return () => {
            clearInterval(timer);
            window.removeEventListener('scroll', onScroll, scrolling);
            window.removeEventListener('pointermove', onActivity);
            window.removeEventListener('keydown', onActivity);
        };
    }, [element, id, website]);
}
