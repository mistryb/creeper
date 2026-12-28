import { Link, useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent, MouseEvent, ReactNode } from 'react';
import { DigestReportView } from '@/components/digest/digest-report';
import { Emitted, Eyebrow, Ok, Prompt, Terminal } from '@/components/ds';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useReadTracking } from '@/hooks/use-read-tracking';
import { trackEvent, trackEventOnce } from '@/lib/analytics';
import { hostOf } from '@/lib/format';
import { login } from '@/routes';
import { show, store } from '@/routes/sample-creeps';
import type { SampleCreep, SampleCreepReceipt } from '@/types';

/** How often to ask after a creep that is still being written. */
const POLL_MS = 2500;

/** Where a tab keeps the creep it is on, so a reload does not lose it. */
const REMEMBERED = 'sample-creep';

type Remembered = { id: string; fresh: boolean };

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
            competitors: creep.competitors?.length ?? 0,
            developments:
                creep.report?.competitors.reduce(
                    (total, section) => total + section.items.length,
                    0,
                ) ?? 0,
        });
    }

    if (creep.status === 'failed') {
        trackEventOnce(creep.id, 'sample-creep-failed', {
            website: creep.website,
            seconds: creep.seconds ?? 0,
        });
    }
}

/**
 * One free creep, run from the landing page: a website goes in, and its
 * competitors and what they have been up to come out, on this page and with
 * no account.
 */
export function SampleCreepTrial({
    signUpLabel,
    children,
}: {
    signUpLabel: string;
    /** Shown until a creep is under way: an example of what one looks like. */
    children?: ReactNode;
}) {
    const form = useHttp<{ website: string }, SampleCreepReceipt>({
        website: '',
    });
    const [creep, setCreep] = useState<SampleCreep | null>(null);
    const [fresh, setFresh] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);

    const isRunning =
        creep !== null &&
        (creep.status === 'queued' || creep.status === 'running');
    const watchedId = isRunning ? creep.id : null;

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
            setFresh(remembered.fresh);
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
                remember({ id: receipt.creep.id, fresh: receipt.fresh });
                setFresh(receipt.fresh);
                setCreep(receipt.creep);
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

    const startOver = (): void => {
        remember(null);
        setCreep(null);
        setProblem(null);
        form.reset();
    };

    if (creep?.status === 'succeeded' && creep.report) {
        return (
            <FinishedCreep
                creep={creep}
                signUpLabel={signUpLabel}
                onStartOver={startOver}
            />
        );
    }

    if (isRunning) {
        return <RunningCreep creep={creep} />;
    }

    const message = form.errors.website ?? problem ?? creep?.error ?? undefined;

    return (
        <>
            <form onSubmit={submit} noValidate className="mb-14">
                <label htmlFor="website" className="sr-only">
                    Your website
                </label>
                <div className="flex flex-col gap-3 sm:flex-row">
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
                        className="h-11 sm:flex-1"
                    />
                    <Button type="submit" size="lg" disabled={form.processing}>
                        {form.processing ? 'Starting…' : 'Creep my rivals'}
                    </Button>
                </div>
                <div id="website-note" aria-live="polite" className="mt-3">
                    {message ? (
                        <InputError message={message} />
                    ) : (
                        <p className="text-[0.9375rem] text-ink-soft">
                            Free. No account, no API key.
                        </p>
                    )}
                </div>
            </form>

            {children}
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

/** What Creeper is doing right now, in its own voice. */
function RunningCreep({ creep }: { creep: SampleCreep }) {
    const elapsed = useElapsedSeconds();
    const found = creep.competitors;

    return (
        <div>
            <Terminal caret className="min-h-46 px-0">
                <Prompt>creeper digest {creep.website}</Prompt>
                {'\n  reading your website'}
                {'\n  finding competitors '}
                {found && (
                    <>
                        <Ok>......... {found.length} found</Ok>
                        {found.map((rival) => (
                            <span key={rival.subject}>
                                {'\n    '}
                                <Emitted>{rival.name}</Emitted>
                                {rival.url && `  ${hostOf(rival.url)}`}
                            </span>
                        ))}
                        {'\n  searching the web for each one '}
                    </>
                )}
            </Terminal>

            <p role="status" className="sr-only">
                {found
                    ? `Found ${found.length} competitors. Looking up what they have been doing.`
                    : `Finding who ${creep.website} competes with.`}
            </p>

            <p className="mt-6 text-[0.9375rem] text-ink-soft">
                This is a real run, so it takes a little while. Keep this page
                open.{' '}
                <span className="font-mono text-[0.8125rem] tabular-nums">
                    {elapsed}s
                </span>
            </p>
        </div>
    );
}

function useElapsedSeconds(): number {
    const [seconds, setSeconds] = useState(0);

    useEffect(() => {
        const startedAt = Date.now();
        const timer = setInterval(
            () => setSeconds(Math.round((Date.now() - startedAt) / 1000)),
            1000,
        );

        return () => clearInterval(timer);
    }, []);

    return seconds;
}

/** The creep itself, and the way to get one every morning. */
function FinishedCreep({
    creep,
    signUpLabel,
    onStartOver,
}: {
    creep: SampleCreep;
    signUpLabel: string;
    onStartOver: () => void;
}) {
    const report = useRef<HTMLDivElement>(null);

    useReadTracking(report, creep);

    const trackSource = (event: MouseEvent): void => {
        if ((event.target as Element).closest('a')) {
            trackEvent('sample-creep-source-opened', {
                website: creep.website,
            });
        }
    };

    return (
        <div>
            <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-t border-rule pt-5 pb-7">
                <Eyebrow>Today's creep</Eyebrow>
                <Eyebrow tone="muted">{creep.website}</Eyebrow>
            </div>
            <div ref={report} onClickCapture={trackSource}>
                {creep.report && (
                    <DigestReportView
                        report={{ ...creep.report, notes: null }}
                        competitors={creep.competitors ?? []}
                    />
                )}
            </div>

            <div className="mt-10">
                <p className="mb-5 max-w-[34rem] text-ink-soft">
                    Sign up and this lands in your inbox every morning, or once
                    a week, for the competitors you pick.
                </p>
                <div className="flex flex-wrap gap-3">
                    <Button asChild size="lg">
                        <Link
                            href={login()}
                            onClick={() =>
                                trackEvent('sample-creep-signup-clicked', {
                                    website: creep.website,
                                })
                            }
                        >
                            {signUpLabel}
                        </Link>
                    </Button>
                    <Button size="lg" variant="secondary" onClick={onStartOver}>
                        Creep another website
                    </Button>
                </div>
            </div>
        </div>
    );
}
