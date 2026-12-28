import { useEffect, useRef } from 'react';

/** Distance between two dots of the grid, in CSS pixels. */
const PITCH = 22;
/** How far from the bug the grid still feels it. */
const REACH = 92;
/** Pixels a second at a full scuttle. */
const TOP_SPEED = 300;
/** Pixels to a unit of the mark, which is drawn on a 16-unit square. */
const MARK_SCALE = 3;

/**
 * The mark's six squares, from AppLogoIcon, around their own centre. The last
 * number is which set of legs a square belongs to: an insect walks by moving
 * three at a time, so the two sets always step in opposition.
 */
const LEGS: [x: number, y: number, set: 1 | -1][] = [
    [-6, -6, 1],
    [-1, -6, -1],
    [3, -2, 1],
    [-2, -2, -1],
    [-6, 3, -1],
    [-1, 3, 1],
];

type Point = { x: number; y: number };

type Field = {
    /** Set off for the perch now, with a ring of light if it is news. */
    visit: (isNews: boolean) => void;
    stop: () => void;
};

/**
 * Runs the field on a canvas until it is stopped. All of it is one canvas and
 * one animation frame, so nothing here can make the page lay itself out again.
 */
function startField(
    canvas: HTMLCanvasElement,
    start: Point | null,
    findPerch: () => DOMRect | null,
): Field {
    const context = canvas.getContext('2d');

    if (!context) {
        return { visit: () => {}, stop: () => {} };
    }

    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const styles = getComputedStyle(canvas);
    const dot = styles.getPropertyValue('--color-ink-line');
    const glow = styles.getPropertyValue('--color-ribbon-pale');
    const body = styles.getPropertyValue('--color-paper-lit');

    const grid = document.createElement('canvas');
    let width = 0;
    let height = 0;
    let columns = 0;
    let rows = 0;
    let heat = new Float32Array(0);

    const bug = { x: 0, y: 0, vx: 0, vy: 0, heading: 0, stride: 0 };
    let goal: Point = { x: 0, y: 0 };
    let restUntil = 0;
    let rings: { x: number; y: number; age: number }[] = [];
    let frame = 0;
    let last = performance.now();

    const measure = (): void => {
        const ratio = Math.min(window.devicePixelRatio || 1, 2);

        width = canvas.clientWidth;
        height = canvas.clientHeight;
        columns = Math.ceil(width / PITCH) + 1;
        rows = Math.ceil(height / PITCH) + 1;
        heat = new Float32Array(columns * rows);

        for (const surface of [canvas, grid]) {
            surface.width = Math.round(width * ratio);
            surface.height = Math.round(height * ratio);
            surface.getContext('2d')?.setTransform(ratio, 0, 0, ratio, 0, 0);
        }

        const paint = grid.getContext('2d');

        if (paint) {
            paint.fillStyle = dot;

            for (let row = 0; row < rows; row++) {
                for (let column = 0; column < columns; column++) {
                    paint.fillRect(column * PITCH - 1, row * PITCH - 1, 2, 2);
                }
            }
        }
    };

    /** Somewhere new to look, kept clear of the words at the bottom left. */
    const wander = (): Point => {
        const perch = findPerch();

        if (perch) {
            const isRoomBeside = perch.right + 130 < width;

            return {
                x:
                    (isRoomBeside ? perch.right + 64 : width - 60) +
                    (Math.random() - 0.5) * 44,
                y:
                    (isRoomBeside
                        ? perch.top + perch.height / 2
                        : height * 0.2) +
                    (Math.random() - 0.5) * 26,
            };
        }

        return width > 900
            ? {
                  x: width * (0.3 + Math.random() * 0.62),
                  y: height * (0.14 + Math.random() * 0.34),
              }
            : {
                  x: width * (0.12 + Math.random() * 0.76),
                  y: height * (0.14 + Math.random() * 0.26),
              };
    };

    const move = (seconds: number, now: number): void => {
        const dx = goal.x - bug.x;
        const dy = goal.y - bug.y;
        const distance = Math.hypot(dx, dy);

        if (distance < 8) {
            if (restUntil === 0) {
                restUntil = now + 350 + Math.random() * 800;
            } else if (now > restUntil) {
                goal = wander();
                restUntil = 0;
            }
        }

        // Long runs weave a little; the last stretch is straight.
        const weave = distance > 90 ? Math.sin(now / 420) * 0.5 : 0;
        const towards = Math.atan2(dy, dx) + weave;
        const wanted = distance < 8 ? 0 : Math.min(TOP_SPEED, distance * 2.6);
        const grip = 1 - Math.exp(-seconds * 7);

        bug.vx += (Math.cos(towards) * wanted - bug.vx) * grip;
        bug.vy += (Math.sin(towards) * wanted - bug.vy) * grip;
        bug.x += bug.vx * seconds;
        bug.y += bug.vy * seconds;

        const speed = Math.hypot(bug.vx, bug.vy);

        bug.stride += speed * seconds * 0.16;

        if (speed > 10) {
            const turn = Math.atan2(bug.vy, bug.vx) - bug.heading;

            // The short way round.
            bug.heading +=
                Math.atan2(Math.sin(turn), Math.cos(turn)) *
                (1 - Math.exp(-seconds * 9));
        }
    };

    const warm = (seconds: number): void => {
        const fade = Math.exp(-seconds * 1.25);

        for (let index = 0; index < heat.length; index++) {
            heat[index] *= fade;
        }

        const reach = Math.ceil(REACH / PITCH);
        const column = Math.round(bug.x / PITCH);
        const row = Math.round(bug.y / PITCH);

        for (let r = row - reach; r <= row + reach; r++) {
            for (let c = column - reach; c <= column + reach; c++) {
                if (r < 0 || c < 0 || r >= rows || c >= columns) {
                    continue;
                }

                const near =
                    1 -
                    Math.hypot(c * PITCH - bug.x, r * PITCH - bug.y) / REACH;

                if (near > 0) {
                    const index = r * columns + c;

                    heat[index] = Math.max(heat[index], near * near);
                }
            }
        }
    };

    const draw = (): void => {
        context.clearRect(0, 0, width, height);
        context.drawImage(grid, 0, 0, width, height);
        context.fillStyle = glow;

        for (let index = 0; index < heat.length; index++) {
            const x = (index % columns) * PITCH;
            const y = Math.floor(index / columns) * PITCH;
            let light = heat[index];

            for (const ring of rings) {
                const edge = Math.abs(
                    Math.hypot(x - ring.x, y - ring.y) - ring.age * 620,
                );

                if (edge < 80) {
                    light = Math.max(
                        light,
                        (1 - edge / 80) * 0.55 * Math.max(0, 1 - ring.age / 2),
                    );
                }
            }

            if (light > 0.02) {
                const size = 2 + light * 6;

                context.globalAlpha = 0.12 + light * 0.6;
                context.fillRect(x - size / 2, y - size / 2, size, size);
            }
        }

        context.globalAlpha = 1;
        context.save();
        context.translate(bug.x, bug.y);
        context.rotate(bug.heading);
        context.scale(MARK_SCALE, MARK_SCALE);
        context.fillStyle = body;

        for (const [x, y, set] of LEGS) {
            context.fillRect(x + Math.sin(bug.stride) * set * 0.9, y, 3, 3);
        }

        context.restore();
    };

    const tick = (now: number): void => {
        // A tab coming back from the background must not leap ahead.
        const seconds = Math.min((now - last) / 1000, 0.05);

        last = now;
        rings = rings
            .map((ring) => ({ ...ring, age: ring.age + seconds }))
            .filter((ring) => ring.age < 2);
        move(seconds, now);
        warm(seconds);
        draw();
        frame = requestAnimationFrame(tick);
    };

    const settle = (): void => {
        measure();

        // Asked for less motion: the bug sits still on a lit patch of grid.
        if (still) {
            warm(0);
            draw();
        }
    };

    const resizing = new ResizeObserver(settle);

    measure();
    goal = wander();
    Object.assign(bug, still ? goal : (start ?? { x: -40, y: height * 0.3 }));
    settle();
    resizing.observe(canvas);

    if (!still) {
        frame = requestAnimationFrame(tick);
    }

    return {
        visit: (isNews) => {
            if (still) {
                return;
            }

            if (isNews) {
                rings.push({ x: bug.x, y: bug.y, age: 0 });
            }

            goal = wander();
            restUntil = 0;
        },
        stop: () => {
            cancelAnimationFrame(frame);
            resizing.disconnect();
        },
    };
}

/**
 * The night Creeper works in: a dot-matrix grid with the mark crawling over
 * it, lighting the dots it passes. Give it something to `perchOn` and it goes
 * and stands beside that.
 */
export function CreepField({
    start,
    perchOn,
    className,
}: {
    /** Where the bug comes in from. Off the left edge when null. */
    start: Point | null;
    /** The id of an element to go to. It roams when null. */
    perchOn: string | null;
    className?: string;
}) {
    const canvas = useRef<HTMLCanvasElement>(null);
    const field = useRef<Field | null>(null);
    const perch = useRef<string | null>(null);
    const startX = start?.x ?? null;
    const startY = start?.y ?? null;

    useEffect(() => {
        if (!canvas.current) {
            return;
        }

        const running = startField(
            canvas.current,
            startX === null || startY === null
                ? null
                : { x: startX, y: startY },
            () =>
                perch.current === null
                    ? null
                    : (document
                          .getElementById(perch.current)
                          ?.getBoundingClientRect() ?? null),
        );

        field.current = running;

        return () => running.stop();
    }, [startX, startY]);

    useEffect(() => {
        const isNews = perch.current === null;

        perch.current = perchOn;

        if (perchOn !== null) {
            field.current?.visit(isNews);
        }
    }, [perchOn]);

    return <canvas ref={canvas} aria-hidden="true" className={className} />;
}
