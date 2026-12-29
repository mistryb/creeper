import { Link } from '@inertiajs/react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import { ExternalLink, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import type { MouseEvent, ReactNode } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { CreepField } from '@/components/marketing/creep-field';
import { MarketingHeading } from '@/components/marketing/type';
import { Button } from '@/components/ui/button';
import { useReadTracking } from '@/hooks/use-read-tracking';
import { trackEvent, trackEventOnce } from '@/lib/analytics';
import { formatDate, formatDay, hostOf } from '@/lib/format';
import { cn } from '@/lib/utils';
import { login } from '@/routes';
import type { DigestReport, DigestSection, SampleCreep } from '@/types';

type Rival = NonNullable<SampleCreep['competitors']>[number];

/** The box on the page a creep's screen opens out of. */
export type Origin = Pick<DOMRect, 'top' | 'right' | 'bottom' | 'left'>;

/** What signing up is called here, and what it takes. */
export type SignUp = { label: string; note: string };

/** How long the bug stays with one rival before the next. */
const VISIT_MS = 3600;

/** The full-width column everything on the screen lines up to. */
const column = 'mx-auto w-full max-w-6xl px-5 sm:px-10';

/**
 * A creep, taking over the whole window: the night it is worked on, then the
 * paper it comes back on, then how to have one every morning.
 */
export function CreepScreen({
    creep,
    open,
    origin,
    startedAt,
    signUp,
    onClose,
    onStartOver,
    onCloseAutoFocus,
}: {
    creep: SampleCreep;
    open: boolean;
    /** Where to open out from. It is simply there when null. */
    origin: Origin | null;
    /** When the visitor asked, in milliseconds. */
    startedAt: number;
    signUp: SignUp;
    onClose: () => void;
    onStartOver: () => void;
    onCloseAutoFocus: (event: Event) => void;
}) {
    return (
        <DialogPrimitive.Root
            open={open}
            onOpenChange={(isOpen) => {
                if (!isOpen) {
                    onClose();
                }
            }}
        >
            <DialogPrimitive.Portal>
                {/* Nothing to see: it is what stops the page behind scrolling. */}
                <DialogPrimitive.Overlay className="fixed inset-0 z-50" />
                <DialogPrimitive.Content
                    aria-describedby={undefined}
                    onOpenAutoFocus={(event) => {
                        // Focus the screen, not its close button.
                        event.preventDefault();
                        (event.currentTarget as HTMLElement).focus();
                    }}
                    onCloseAutoFocus={onCloseAutoFocus}
                    className="fixed inset-0 z-50 font-sans outline-none data-[state=closed]:animate-out data-[state=closed]:duration-300 data-[state=closed]:fade-out-0 motion-reduce:animate-none!"
                >
                    <DialogPrimitive.Title className="sr-only">
                        Creeping {creep.website}
                    </DialogPrimitive.Title>
                    <ScreenBody
                        key={creep.id}
                        creep={creep}
                        origin={origin}
                        startedAt={startedAt}
                        signUp={signUp}
                        onStartOver={onStartOver}
                    />
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

function ScreenBody({
    creep,
    origin,
    startedAt,
    signUp,
    onStartOver,
}: {
    creep: SampleCreep;
    origin: Origin | null;
    startedAt: number;
    signUp: SignUp;
    onStartOver: () => void;
}) {
    const screen = useRef<HTMLDivElement>(null);
    const isFinished = creep.status === 'succeeded' && creep.report !== null;
    // Opened on a creep that was already done, there is no night to show.
    const [hasNight, setHasNight] = useState(!isFinished);
    const [cameFromNight] = useState(!isFinished);

    // Open out of the box the visitor just used, to fill the window.
    useLayoutEffect(() => {
        if (
            !origin ||
            !screen.current ||
            window.matchMedia('(prefers-reduced-motion: reduce)').matches
        ) {
            return;
        }

        const { top, right, bottom, left } = origin;
        const opening = screen.current.animate(
            [
                {
                    clipPath: `inset(${top}px ${window.innerWidth - right}px ${window.innerHeight - bottom}px ${left}px)`,
                },
                { clipPath: 'inset(0px 0px 0px 0px)' },
            ],
            { duration: 750, easing: 'cubic-bezier(0.76, 0, 0.24, 1)' },
        );

        return () => opening.cancel();
    }, [origin]);

    return (
        <div ref={screen} className="absolute inset-0 overflow-hidden">
            {hasNight && (
                <Night
                    creep={creep}
                    origin={origin}
                    startedAt={startedAt}
                    isOver={isFinished}
                    onStartOver={onStartOver}
                />
            )}

            {isFinished && creep.report && (
                <Morning
                    creep={creep}
                    report={creep.report}
                    signUp={signUp}
                    feedsIn={cameFromNight}
                    onFedIn={() => setHasNight(false)}
                    onStartOver={onStartOver}
                />
            )}

            <p role="status" className="sr-only">
                {isFinished
                    ? 'The creep is ready.'
                    : creep.competitors?.length
                      ? `Found ${creep.competitors.length} competitors. Looking for what they have been doing.`
                      : ''}
            </p>
        </div>
    );
}

/** The bar across the top, in the same place by night and by morning. */
function TopBar({
    children,
    isNight = false,
}: {
    children?: ReactNode;
    isNight?: boolean;
}) {
    return (
        <div
            className={cn(
                column,
                'flex h-16 shrink-0 items-center gap-4',
                isNight ? 'text-paper-lit' : 'text-ink',
            )}
        >
            <span className="inline-flex items-center gap-2 label-micro text-[0.8125rem] font-semibold tracking-[0.22em]">
                <AppLogoIcon className="size-4" />
                <span className="max-sm:sr-only">Creeper</span>
            </span>
            {children}
            <DialogPrimitive.Close
                className={cn(
                    '-mr-2.5 inline-flex size-10 cursor-pointer items-center justify-center outline-none focus-visible:ring-2',
                    isNight
                        ? 'ml-auto text-ribbon-pale hover:text-paper-lit focus-visible:ring-ribbon-pale'
                        : 'text-ink-soft hover:text-ink focus-visible:ring-ring',
                )}
            >
                <X aria-hidden="true" className="size-5" />
                <span className="sr-only">Close</span>
            </DialogPrimitive.Close>
        </div>
    );
}

/** While it is being worked on. */
function Night({
    creep,
    origin,
    startedAt,
    isOver,
    onStartOver,
}: {
    creep: SampleCreep;
    origin: Origin | null;
    startedAt: number;
    /** The paper is on its way up over this. */
    isOver: boolean;
    onStartOver: () => void;
}) {
    const rivals = creep.competitors ?? [];
    const visiting = useVisit(rivals.length);
    const hasFailed = creep.status === 'failed';
    const hasRivals = rivals.length > 0 && !hasFailed;

    return (
        <div
            inert={isOver}
            className="absolute inset-0 flex flex-col bg-ink text-paper-lit"
        >
            <CreepField
                start={
                    origin && {
                        x: origin.left + 24,
                        y: (origin.top + origin.bottom) / 2,
                    }
                }
                perchOn={hasRivals ? `rival-${visiting}` : null}
                className="absolute inset-0 size-full"
            />

            <div className="relative flex min-h-0 flex-1 flex-col">
                <TopBar isNight />

                <div
                    className={cn(
                        column,
                        'grid min-h-0 flex-1 content-end pb-8 sm:pb-12',
                    )}
                >
                    <div
                        className={cn(
                            'self-end transition duration-500 [grid-area:1/1]',
                            hasRivals && '-translate-y-6 opacity-0',
                        )}
                        aria-hidden={hasRivals}
                    >
                        {/* Held back until the bug has got out of its way. */}
                        <div className="overflow-hidden">
                            <MarketingHeading
                                size="hero"
                                as="h2"
                                className="creep-rise max-w-[16ch] pb-[0.12em] wrap-anywhere [animation-delay:550ms]"
                            >
                                {hasFailed
                                    ? 'This one got away.'
                                    : `Finding out who ${creep.website} is up against.`}
                            </MarketingHeading>
                        </div>
                    </div>

                    {hasRivals && (
                        <div className="self-end [grid-area:1/1]">
                            <p className="mb-4 text-lg wrap-anywhere text-ribbon-pale sm:text-xl">
                                {creep.company ?? creep.website} is up against
                            </p>
                            <ul className="text-[clamp(2.25rem,7vw,4.75rem)] leading-[1.12] font-semibold tracking-[-0.035em]">
                                {rivals.map((rival, index) => (
                                    <li
                                        key={rival.subject}
                                        className="overflow-hidden"
                                    >
                                        <span
                                            id={`rival-${index}`}
                                            style={{
                                                animationDelay: `${200 + index * 130}ms`,
                                            }}
                                            className={cn(
                                                'creep-rise inline-block max-w-full truncate pr-2 pb-[0.08em] align-bottom transition-opacity duration-700',
                                                index !== visiting &&
                                                    'opacity-50',
                                            )}
                                        >
                                            {rival.name}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </div>

                <div className={cn(column, 'pb-8')}>
                    <div className="flex items-end justify-between gap-8 border-t border-ink-line pt-5">
                        {hasFailed ? (
                            <div className="space-y-5">
                                <p className="max-w-[34rem] text-ribbon-pale">
                                    {creep.error}
                                </p>
                                <Button size="lg" onClick={onStartOver}>
                                    Try another website
                                </Button>
                            </div>
                        ) : (
                            <>
                                <WhatNow
                                    creep={creep}
                                    rivals={rivals}
                                    visiting={visiting}
                                />
                                <Elapsed startedAt={startedAt} />
                            </>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}

/**
 * What Creeper is on. Once there are rivals this is why each was picked, which
 * is worth reading while the rest is being written. They are stacked in one
 * grid cell, so the tallest sets the height and nothing jumps between them.
 */
function WhatNow({
    creep,
    rivals,
    visiting,
}: {
    creep: SampleCreep;
    rivals: Rival[];
    visiting: number;
}) {
    const lines =
        rivals.length > 0
            ? rivals.map((rival) => ({
                  key: rival.subject,
                  title: `Looking for news of ${rival.name}`,
                  detail: rival.reason,
              }))
            : [
                  {
                      key: 'reading',
                      title: `Reading ${creep.website}`,
                      detail: 'Then searching the web for whoever sells the same thing to the same people.',
                  },
              ];

    return (
        <div className="grid min-h-20 min-w-0 flex-1">
            {lines.map((line, index) => {
                const isShown = rivals.length === 0 || index === visiting;

                return (
                    <div
                        key={line.key}
                        aria-hidden={!isShown}
                        className={cn(
                            'max-w-[36rem] transition-opacity duration-500 [grid-area:1/1]',
                            isShown ? 'opacity-100 delay-200' : 'opacity-0',
                        )}
                    >
                        <p className="font-medium wrap-anywhere">
                            {line.title}
                        </p>
                        <p className="mt-1 line-clamp-3 text-[0.9375rem] text-ribbon-pale">
                            {line.detail}
                        </p>
                    </div>
                );
            })}
        </div>
    );
}

function Elapsed({ startedAt }: { startedAt: number }) {
    const [seconds, setSeconds] = useState(() =>
        Math.max(0, Math.round((Date.now() - startedAt) / 1000)),
    );

    useEffect(() => {
        const timer = setInterval(
            () =>
                setSeconds(
                    Math.max(0, Math.round((Date.now() - startedAt) / 1000)),
                ),
            1000,
        );

        return () => clearInterval(timer);
    }, [startedAt]);

    return (
        <p
            aria-hidden="true"
            className="shrink-0 numeral-dot text-4xl text-ribbon-pale sm:text-6xl"
        >
            {seconds}s
        </p>
    );
}

/** Which rival the bug is with: each in turn, for as long as it takes. */
function useVisit(count: number): number {
    const [turn, setTurn] = useState(0);

    useEffect(() => {
        if (count < 2) {
            return;
        }

        const timer = setInterval(
            () => setTurn((current) => current + 1),
            VISIT_MS,
        );

        return () => clearInterval(timer);
    }, [count]);

    return count === 0 ? 0 : turn % count;
}

/** The finished creep, on a sheet of printer paper that scrolls. */
function Morning({
    creep,
    report,
    signUp,
    feedsIn,
    onFedIn,
    onStartOver,
}: {
    creep: SampleCreep;
    report: DigestReport;
    signUp: SignUp;
    /** Fed up over the night, rather than there from the start. */
    feedsIn: boolean;
    onFedIn: () => void;
    onStartOver: () => void;
}) {
    const sheet = useRef<HTMLDivElement>(null);
    const body = useRef<HTMLDivElement>(null);

    useReadTracking(body, creep);

    // So the arrow keys and the space bar scroll it straight away.
    useEffect(() => {
        sheet.current?.focus({ preventScroll: true });
    }, []);

    const named = new Map(
        (creep.competitors ?? []).map((rival) => [rival.subject, rival]),
    );
    const busy = report.competitors.filter(({ items }) => items.length > 0);
    const quiet = report.competitors.filter(({ items }) => items.length === 0);

    const trackSource = (event: MouseEvent): void => {
        if ((event.target as Element).closest('a')) {
            trackEvent('sample-creep-source-opened', {
                website: creep.website,
            });
        }
    };

    return (
        <div
            ref={sheet}
            tabIndex={-1}
            onAnimationEnd={(event) => {
                if (event.target === event.currentTarget) {
                    onFedIn();
                }
            }}
            className={cn(
                'absolute inset-0 overflow-y-auto overscroll-contain bg-paper text-ink outline-none',
                feedsIn && 'creep-feed',
            )}
        >
            <div className="sticky top-0 z-10 border-b border-rule bg-paper">
                <TopBar>
                    <p className="min-w-0 flex-1 truncate text-sm text-ink-soft">
                        {creep.website}
                    </p>
                    <Button asChild size="sm">
                        <SignUpLink website={creep.website} from="bar">
                            Get this daily
                        </SignUpLink>
                    </Button>
                </TopBar>
            </div>

            <div className="relative">
                <Sprockets className="left-0" />
                <Sprockets className="right-0" />

                <div
                    ref={body}
                    onClickCapture={trackSource}
                    className={cn(column, 'pt-14 pb-20 sm:pt-24 sm:pb-28')}
                >
                    <p className="mb-5 text-ink-soft">
                        What {creep.company ?? creep.website}&rsquo;s rivals
                        have been up to
                    </p>
                    <h2 className="mb-14 max-w-[24ch] text-[clamp(1.875rem,4.6vw,3.5rem)] leading-[1.08] font-semibold tracking-[-0.03em] text-balance sm:mb-20">
                        {report.headline}
                    </h2>

                    {busy.map((section) => (
                        <RivalNews
                            key={section.subject}
                            section={section}
                            rival={named.get(section.subject) ?? null}
                        />
                    ))}

                    {quiet.length > 0 && (
                        <div className="grid gap-x-12 gap-y-3 border-t border-rule pt-8 md:grid-cols-[15rem_1fr]">
                            <h3 className="text-xl font-semibold tracking-[-0.015em]">
                                All quiet
                            </h3>
                            <ul className="max-w-[42rem] space-y-3 text-ink-soft">
                                {quiet.map((section) => (
                                    <li key={section.subject}>
                                        <strong className="font-medium text-ink">
                                            {named.get(section.subject)?.name ??
                                                'Another rival'}
                                        </strong>
                                        . {section.summary}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </div>
            </div>

            <Offer
                creep={creep}
                report={report}
                signUp={signUp}
                onStartOver={onStartOver}
            />
        </div>
    );
}

function Sprockets({ className }: { className: string }) {
    return (
        <div
            aria-hidden="true"
            className={cn(
                'sprocket-holes absolute inset-y-0 hidden w-10 border-dashed border-rule lg:block',
                className === 'left-0' ? 'border-r' : 'border-l',
                className,
            )}
        />
    );
}

/** One rival and everything it did, with its name kept in view alongside. */
function RivalNews({
    section,
    rival,
}: {
    section: DigestSection;
    rival: Rival | null;
}) {
    return (
        <section className="grid gap-x-12 gap-y-5 border-t border-rule pt-8 pb-14 md:grid-cols-[15rem_1fr]">
            <div className="self-start md:sticky md:top-24">
                <h3 className="text-2xl font-semibold tracking-[-0.02em] wrap-anywhere">
                    {rival?.name ?? 'Another rival'}
                </h3>
                {rival?.url && <SourceLink url={rival.url} />}
            </div>

            <div className="max-w-[42rem]">
                <p className="text-lg leading-relaxed">{section.summary}</p>

                <ul className="mt-6 divide-y divide-rule border-t border-rule">
                    {section.items.map((item, index) => (
                        <li key={index} className="py-5">
                            <div className="flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1">
                                <h4 className="font-semibold">{item.title}</h4>
                                {item.date && (
                                    <time
                                        dateTime={item.date}
                                        className="text-sm text-ink-soft tabular-nums"
                                    >
                                        {formatDay(item.date)}
                                    </time>
                                )}
                            </div>
                            {item.detail && (
                                <p className="mt-1.5 text-ink-soft">
                                    {item.detail}
                                </p>
                            )}
                            {item.url && <SourceLink url={item.url} />}
                        </li>
                    ))}
                </ul>
            </div>
        </section>
    );
}

function SourceLink({ url }: { url: string }) {
    return (
        <a
            href={url}
            target="_blank"
            rel="noreferrer noopener"
            className="mt-2 inline-flex items-center gap-1.5 text-sm text-ribbon underline decoration-rule underline-offset-4 hover:decoration-ribbon"
        >
            {hostOf(url)}
            <ExternalLink aria-hidden="true" className="size-3.5" />
        </a>
    );
}

/**
 * Why to sign up: this same creep as tomorrow's email, and the two things an
 * account can change about it.
 */
function Offer({
    creep,
    report,
    signUp,
    onStartOver,
}: {
    creep: SampleCreep;
    report: DigestReport;
    signUp: SignUp;
    onStartOver: () => void;
}) {
    const offer = useRef<HTMLElement>(null);
    const { id, website } = creep;

    useEffect(() => {
        if (!offer.current) {
            return;
        }

        // Seen once it is a third of the way up the screen. Measured against
        // the screen and not the offer, which is several screens tall on a
        // phone held sideways.
        const seen = new IntersectionObserver(
            ([entry]) => {
                if (entry.isIntersecting) {
                    trackEventOnce(id, 'sample-creep-offer-seen', { website });
                }
            },
            { rootMargin: '0px 0px -33% 0px' },
        );

        seen.observe(offer.current);

        return () => seen.disconnect();
    }, [id, website]);

    const [first, second] = creep.competitors ?? [];

    return (
        <section ref={offer} className="bg-ink text-paper-lit">
            <div
                className={cn(
                    column,
                    'grid gap-x-16 gap-y-14 py-20 sm:py-28 lg:grid-cols-[1fr_26rem]',
                )}
            >
                <div>
                    <MarketingHeading className="max-w-[18ch]">
                        Wake up to the next one in your inbox.
                    </MarketingHeading>

                    <dl className="mt-10 max-w-[36rem] divide-y divide-ink-line border-y border-ink-line">
                        <Benefit title="It comes to you">
                            Creeper emails you what your rivals have been up to,
                            every morning or once a week on Monday.
                        </Benefit>
                        <Benefit title="You pick who it follows">
                            {first && second
                                ? `Keep ${first.name}, drop ${second.name}, add the ones we missed.`
                                : 'Keep the rivals that matter, drop the rest, add the ones we missed.'}{' '}
                            You can say where to start looking for each.
                        </Benefit>
                        <Benefit title="It knows what you know">
                            Tell it what you sell, who buys it and what you have
                            heard about each rival. That steers what it looks
                            for.
                        </Benefit>
                    </dl>

                    <div className="mt-10 flex flex-wrap gap-3">
                        <Button
                            asChild
                            size="lg"
                            className="border-ribbon-pale bg-ribbon-pale text-ink hover:bg-paper-lit focus-visible:ring-ribbon-pale focus-visible:ring-offset-ink"
                        >
                            <SignUpLink website={website} from="offer">
                                {signUp.label}
                            </SignUpLink>
                        </Button>
                        <Button
                            size="lg"
                            variant="ghost"
                            onClick={onStartOver}
                            className="border-ink-line text-paper-lit hover:bg-ink-lift hover:text-paper-lit focus-visible:ring-ribbon-pale focus-visible:ring-offset-ink"
                        >
                            Creep another website
                        </Button>
                    </div>
                    <p className="mt-4 max-w-[34rem] text-[0.9375rem] text-ribbon-pale">
                        {signUp.note}
                    </p>
                </div>

                <EmailPreview creep={creep} report={report} />
            </div>
        </section>
    );
}

function Benefit({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div className="py-5">
            <dt className="font-semibold">{title}</dt>
            <dd className="mt-1 text-ribbon-pale">{children}</dd>
        </div>
    );
}

/** Their own creep, as the email it would arrive as. */
function EmailPreview({
    creep,
    report,
}: {
    creep: SampleCreep;
    report: DigestReport;
}) {
    const named = new Map(
        (creep.competitors ?? []).map((rival) => [rival.subject, rival.name]),
    );
    const tomorrow = new Date();

    tomorrow.setDate(tomorrow.getDate() + 1);

    return (
        <figure className="self-center">
            <div
                aria-hidden="true"
                className="overflow-hidden rounded-card bg-card text-sm text-ink"
            >
                <div className="flex items-center gap-3 border-b border-rule px-5 py-4">
                    <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-ink text-paper-lit">
                        <AppLogoIcon className="size-4" />
                    </span>
                    <div className="min-w-0">
                        <p className="font-semibold">Creeper</p>
                        <p className="truncate text-ink-soft">
                            {creep.company ?? creep.website} competitor digest
                        </p>
                    </div>
                    <p className="ml-auto shrink-0 self-start text-ink-soft">
                        {formatDate(tomorrow.toISOString())}
                    </p>
                </div>
                <div className="max-h-72 space-y-4 mask-b-from-60% px-5 py-5">
                    <p className="text-base leading-snug font-semibold">
                        {report.headline}
                    </p>
                    {report.competitors.map((section) => (
                        <div key={section.subject}>
                            <p className="font-medium">
                                {named.get(section.subject) ?? 'Another rival'}
                            </p>
                            <p className="line-clamp-2 text-ink-soft">
                                {section.summary}
                            </p>
                        </div>
                    ))}
                </div>
            </div>
            <figcaption className="mt-4 text-sm text-ribbon-pale">
                Today&rsquo;s creep, the way it looks as an email.
            </figcaption>
        </figure>
    );
}

function SignUpLink({
    website,
    from,
    children,
    ...props
}: {
    website: string;
    from: 'bar' | 'offer';
    children: ReactNode;
} & Omit<React.ComponentProps<typeof Link>, 'href' | 'onClick'>) {
    return (
        <Link
            {...props}
            href={login()}
            onClick={() =>
                trackEvent('sample-creep-signup-clicked', { website, from })
            }
        >
            {children}
        </Link>
    );
}
