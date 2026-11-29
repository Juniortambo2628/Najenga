/*
 * The sums behind the 3D view of a floor plan (docs/plan-drawings.md,
 * phase 3), kept apart from three.js so they can be tested: how big the plan
 * is in metres, how far each zone was on a given day, and the dates the
 * slider runs between.
 */

export const DEFAULT_PLAN_WIDTH_M = 15;
export const WALL_HEIGHT_M = 2.7;

/** The plan's height as a share of its width (rooms' y run from 0 to this). */
export const planRatio = (plan) => (plan.width && plan.height ? plan.height / plan.width : 0.75);

/** A room's area in plan-width units squared (shoelace), with y scaled by the plan's ratio. */
export function outlineArea(outline = [], ratio = 1) {
    let sum = 0;
    for (let i = 0; i < outline.length; i += 1) {
        const [x1, y1] = outline[i];
        const [x2, y2] = outline[(i + 1) % outline.length];
        sum += x1 * y2 * ratio - x2 * y1 * ratio;
    }
    return Math.abs(sum) / 2;
}

/**
 * How many metres the plan's width is. Rooms with a stated area give it
 * (the middle of their answers, so one wrong area doesn't skew it); without
 * any, a typical house plot.
 */
export function planWidthMetres(plan) {
    const ratio = planRatio(plan);
    const answers = (plan.rooms || [])
        .filter((r) => r.area_m2 > 0)
        .map((r) => ({ area: r.area_m2, units: outlineArea(r.outline, ratio) }))
        .filter((r) => r.units > 0.0005)
        .map((r) => Math.sqrt(r.area / r.units))
        .sort((a, b) => a - b);
    if (!answers.length) return DEFAULT_PLAN_WIDTH_M;
    const mid = Math.floor(answers.length / 2);
    const width = answers.length % 2 ? answers[mid] : (answers[mid - 1] + answers[mid]) / 2;
    return Math.min(200, Math.max(3, width));
}

const day = (value) => (value ? String(value).slice(0, 10) : null);

/**
 * How far a zone was on a day, from 0 to 1, or null when there is nothing to
 * measure: its checkpoints signed off by then, else its milestones completed
 * by then (by their end date).
 */
export function progressOn(zone, date) {
    if (!zone) return null;
    const on = day(date);
    const checkpoints = zone.checkpoints || [];
    if (checkpoints.length) {
        return checkpoints.filter((signed) => signed && day(signed) <= on).length / checkpoints.length;
    }
    const milestones = zone.milestones || [];
    if (milestones.length) {
        return milestones.filter((m) => m.status === 'completed' && day(m.end_date || m.start_date) <= on).length / milestones.length;
    }
    return null;
}

/** The days between two dates (inclusive of the first), as YYYY-MM-DD. */
export function daysBetween(start, end) {
    const a = new Date(`${day(start)}T00:00:00Z`);
    const b = new Date(`${day(end)}T00:00:00Z`);
    return Math.max(0, Math.round((b - a) / 86400000));
}

/** The date `n` days after `start`. */
export function addDays(start, n) {
    const d = new Date(`${day(start)}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + n);
    return d.toISOString().slice(0, 10);
}

/** A room's walls: one segment per edge, in metres, as [x1, z1, x2, z2]. */
export function wallSegments(outline = [], widthM = DEFAULT_PLAN_WIDTH_M, ratio = 1) {
    return outline.map(([x1, y1], i) => {
        const [x2, y2] = outline[(i + 1) % outline.length];
        return [x1 * widthM, y1 * ratio * widthM, x2 * widthM, y2 * ratio * widthM];
    });
}

/** A pin on the plan on a day: there once it was made. */
export const pinShownOn = (pin, date) => !pin.created_at || day(pin.created_at) <= day(date);

/** A room's colour for how far its zone was (0 to 1, or null): as on the 2D map. */
export function progressColour(progress) {
    if (progress === null || progress === undefined) return 0x94a3b8;
    if (progress >= 1) return 0x10b981;
    if (progress > 0) return 0xf59e0b;
    return 0xe11d48;
}

/** How tall a room's walls stand for how far its zone was: a footing, rising to full height when done. */
export const wallHeightFor = (progress) => WALL_HEIGHT_M * (0.12 + 0.88 * (progress ?? 0));
