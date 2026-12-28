import { useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import InputError from '@/components/input-error';
import { CreepScreen } from '@/components/marketing/creep-screen';
import type { Origin, SignUp } from '@/components/marketing/creep-screen';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { trackEvent, trackEventOnce } from '@/lib/analytics';
import { show, store } from '@/routes/sample-creeps';
import type { SampleCreep, SampleCreepReceipt } from '@/types';

/** How often to ask after a creep that is still being written. */
const POLL_MS = 2500;

/** Where a tab keeps the creep it is on, so a reload does not lose it. */
const REMEMBERED = 'sample-creep';

type Remembered = {
    id: string;
    fresh: boolean;
    /** When it was asked for, in milliseconds. */
    startedAt: number;
    /** Whether its screen was up, so a reload comes back to the same place. */
    open: boolean;
};

function recall(): Remembered | null {
    try {
        return JSON.parse(sessionStorage.getItem(REMEMBERED) ?? 'null');
    } catch {
        return null;
    }
}

function remember(creep: Remembered | null): void {
    try {
        if (creep === null) {
            sessionStorage.removeItem(REMEMBERED);
        } else {
            sessionStorage.setItem(REMEMBERED, JSON.stringify(creep));
        }
    } catch {
        // Without storage a reload starts over, which is fine.
    }
}

/** The body of a refusal, or nothing if it was not one of ours. */
function refusal(body: string): {
    message?: string;
    limit?: string;
    website?: string;
} {
    try {
        return JSON.parse(body) ?? {};
    } catch {
        return {};
    }
}

/**
 * Everything worth knowing about how a run went, sent once per creep. Only
 * for a run this visitor started: somebody shown a creep that already existed
 * did not wait for it, and would count its time twice.
 */
function trackOutcome(creep: SampleCreep, fresh: boolean): void {
    if (!fresh) {
        return;
    }

    if (creep.status === 'succeeded') {
        trackEventOnce(creep.id, 'sample-creep-completed', {
            website: creep.website,
            seconds: creep.seconds ?? 0,
            waited: creep.waited ?? 0,
            competitors: creep.competitors?.length ?? 0,
            developments:
                creep.report?.competitors.reduce(
                    (total, section) => total + section.items.length,
                    0,
                ) ?? 0,
        });
    }

    if (creep.status === 'failed') {
        // A run whose worker died never finished, so it has no time to give;
        // a zero would drag the average down.
        trackEventOnce(creep.id, 'sample-creep-failed', {
            website: creep.website,
            ...(creep.seconds === null ? {} : { seconds: creep.seconds }),
            ...(creep.waited === null ? {} : { waited: creep.waited }),
        });
    }
}

/**
 * One free creep, run from the landing page: a website goes in, and its
 * competitors and what they have been up to come out, with no account. The
 * form is all that sits on the page; the creep itself takes over the window.
 */
export function SampleCreepTrial({
    signUp,
    children,
}: {
    signUp: SignUp;
    /** Shown under the form: an example of what a creep looks like. */
    children?: ReactNode;
}) {
    const form = useHttp<{ website: string }, SampleCreepReceipt>({
        website: '',
    });
    const box = useRef<HTMLDivElement>(null);
    const [creep, setCreep] = useState<SampleCreep | null>(null);
    const [run, setRun] = useState<Remembered | null>(null);
    const [origin, setOrigin] = useState<Origin | null>(null);
    const [problem, setProblem] = useState<string | null>(null);

    const isRunning =
        creep !== null &&
        (creep.status === 'queued' || creep.status === 'running');
    const watchedId = isRunning ? creep.id : null;
    const fresh = run?.fresh ?? false;

    const keep = (next: Remembered): void => {
        remember(next);
        setRun(next);
    };

    // Pick up the creep this tab was on before it was reloaded.
    useEffect(() => {
        const remembered = recall();

        if (remembered === null) {
            return;
        }

        let isCurrent = true;

        void fetchCreep(remembered.id).then((found) => {
            if (!isCurrent) {
                return;
            }

            if (found === null) {
                remember(null);

                return;
            }

            // Anything asked for in the meantime wins.
            setCreep((current) => current ?? found);
            setRun((current) => current ?? remembered);
            trackOutcome(found, remembered.fresh);
        });

        return () => {
            isCurrent = false;
        };
    }, []);

    useEffect(() => {
        if (watchedId === null) {
            return;
        }

        let timer: ReturnType<typeof setTimeout>;
        let isCurrent = true;

        const ask = async (): Promise<void> => {
            const latest = await fetchCreep(watchedId);

            if (!isCurrent) {
                return;
            }

            // A dropped request is not an answer; ask again.
            if (latest !== null) {
                setCreep(latest);
                trackOutcome(latest, fresh);
            }

            timer = setTimeout(ask, POLL_MS);
        };

        timer = setTimeout(ask, POLL_MS);

        return () => {
            isCurrent = false;
            clearTimeout(timer);
        };
    }, [watchedId, fresh]);

    const submit = (event: FormEvent): void => {
        event.preventDefault();
        setProblem(null);

        form.post(store.url(), {
            onSuccess: (receipt) => {
                setOrigin(box.current?.getBoundingClientRect() ?? null);
                setCreep(receipt.creep);
                keep({
                    id: receipt.creep.id,
                    fresh: receipt.fresh,
                    startedAt: Date.now(),
                    open: true,
                });
                trackEvent('sample-creep-requested', {
                    website: receipt.creep.website,
                    fresh: receipt.fresh,
                    website_requests: receipt.website_requests,
                    visitor_requests: receipt.visitor_requests,
                });
            },
            onHttpException: (response) => {
                if (response.status !== 429) {
                    setProblem('Something went wrong on our side. Try again.');

                    return;
                }

                const { message, limit, website } = refusal(response.data);

                setProblem(
                    limit && message
                        ? message
                        : 'That is a lot of websites. Give it a minute.',
                );
                trackEvent('sample-creep-limited', {
                    limit: limit ?? 'rate',
                    ...(website ? { website } : {}),
                });
            },
            onNetworkError: () =>
                setProblem('We could not reach Creeper. Try again.'),
        }).catch(() => {
            // Already told the visitor, above.
        });
    };

    const reopen = (): void => {
        if (run) {
            setOrigin(box.current?.getBoundingClientRect() ?? null);
            keep({ ...run, open: true });
        }
    };

    const close = (): void => {
        if (run) {
            keep({ ...run, open: false });
        }
    };

    const startOver = (): void => {
        form.reset();
        setProblem(null);
        close();
    };

    const message = form.errors.website ?? problem ?? creep?.error ?? undefined;

    return (
        <>
            <div ref={box}>
                {isRunning ? (
                    <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 bg-ink px-5 py-4 text-paper-lit">
                        <p className="min-w-0 wrap-anywhere">
                            Still creeping {creep.website}
                        </p>
                        <Button size="sm" variant="secondary" onClick={reopen}>
                            Watch
                        </Button>
                    </div>
                ) : (
                    <form
                        onSubmit={submit}
                        noValidate
                        className="flex flex-col gap-3 sm:flex-row"
                    >
                        <label htmlFor="website" className="sr-only">
                            Your website
                        </label>
                        <Input
                            id="website"
                            name="website"
                            type="text"
                            inputMode="url"
                            autoComplete="url"
                            autoCapitalize="none"
                            spellCheck={false}
                            placeholder="yourcompany.com"
                            value={form.data.website}
                            onChange={(event) =>
                                form.setData('website', event.target.value)
                            }
                            aria-invalid={message ? true : undefined}
                            aria-describedby="website-note"
                            className="h-14 px-4 text-lg sm:flex-1 md:text-lg"
                        />
                        <Button
                            type="submit"
                            size="lg"
                            className="h-14 px-8"
                            disabled={form.processing}
                        >
                            {form.processing ? 'Starting…' : 'Creep my rivals'}
                        </Button>
                    </form>
                )}
            </div>

            <div id="website-note" aria-live="polite" className="mt-3 mb-14">
                {message ? (
                    <InputError message={message} />
                ) : creep?.status === 'succeeded' ? (
                    <p className="text-[0.9375rem] text-ink-soft">
                        Your creep of {creep.website} is ready.{' '}
                        <button
                            type="button"
                            onClick={reopen}
                            className="cursor-pointer font-medium text-ribbon underline decoration-rule underline-offset-4 hover:decoration-ribbon"
                        >
                            Read it again
                        </button>
                    </p>
                ) : (
                    <p className="text-[0.9375rem] text-ink-soft">
                        {isRunning
                            ? 'It carries on while you look around.'
                            : 'Free. No account, no API key.'}
                    </p>
                )}
            </div>

            {children}

            {creep && run && (
                <CreepScreen
                    creep={creep}
                    open={run.open}
                    origin={origin}
                    startedAt={run.startedAt}
                    signUp={signUp}
                    onClose={close}
                    onStartOver={startOver}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        box.current
                            ?.querySelector<HTMLElement>('input, button')
                            ?.focus({ preventScroll: true });
                    }}
                />
            )}
        </>
    );
}

/** One look at a creep, or null if it could not be had. */
async function fetchCreep(id: string): Promise<SampleCreep | null> {
    try {
        const response = await fetch(show.url(id), {
            headers: { Accept: 'application/json' },
        });

        return response.ok ? await response.json() : null;
    } catch {
        return null;
    }
}
