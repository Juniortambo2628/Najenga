import { describe, it, expect } from 'vitest';
import { addDays, daysBetween, outlineArea, pinShownOn, planWidthMetres, progressColour, progressOn, wallHeightFor, wallSegments, DEFAULT_PLAN_WIDTH_M, WALL_HEIGHT_M } from '../../../resources/js/Utils/plan3d';

const square = (x, y, s) => [[x, y], [x + s, y], [x + s, y + s], [x, y + s]];

describe('plan3d', () => {
    it('works out how wide the plan is from the rooms with an area', () => {
        // A room a fifth of the width each way, 16 m²: 4 m a side, so the plan is 20 m wide.
        const plan = { width: 1000, height: 1000, rooms: [{ outline: square(0.1, 0.1, 0.2), area_m2: 16 }, { outline: square(0.5, 0.5, 0.2), area_m2: 16 }] };
        expect(outlineArea(square(0, 0, 0.2))).toBeCloseTo(0.04);
        expect(planWidthMetres(plan)).toBeCloseTo(20);
        expect(planWidthMetres({ rooms: [{ outline: square(0, 0, 0.2), area_m2: null }] })).toBe(DEFAULT_PLAN_WIDTH_M);
    });

    it('measures a zone on a day by its checkpoints, else its milestones', () => {
        const zone = { checkpoints: ['2026-06-12', '2026-07-01', null], milestones: [] };
        expect(progressOn(zone, '2026-06-01')).toBe(0);
        expect(progressOn(zone, '2026-06-12')).toBeCloseTo(1 / 3);
        expect(progressOn(zone, '2026-12-01')).toBeCloseTo(2 / 3);
        const byMilestones = { checkpoints: [], milestones: [{ status: 'completed', end_date: '2026-05-01' }, { status: 'in_progress', end_date: '2026-04-01' }] };
        expect(progressOn(byMilestones, '2026-05-02')).toBe(0.5);
        expect(progressOn({ checkpoints: [], milestones: [] }, '2026-05-02')).toBeNull();
        expect(progressOn(undefined, '2026-05-02')).toBeNull();
    });

    it('steps through dates, raises walls and colours rooms', () => {
        expect(daysBetween('2026-06-01', '2026-07-01')).toBe(30);
        expect(addDays('2026-06-01', 30)).toBe('2026-07-01');
        expect(wallHeightFor(1)).toBeCloseTo(WALL_HEIGHT_M);
        expect(wallHeightFor(null)).toBeLessThan(0.5);
        expect(progressColour(1)).toBe(0x10b981);
        expect(progressColour(0.5)).toBe(0xf59e0b);
        expect(progressColour(0)).toBe(0xe11d48);
        expect(progressColour(null)).toBe(0x94a3b8);
        expect(wallSegments(square(0, 0, 0.5), 10, 1)).toHaveLength(4);
        expect(wallSegments(square(0, 0, 0.5), 10, 1)[0]).toEqual([0, 0, 5, 0]);
        expect(pinShownOn({ created_at: '2026-06-10T08:00:00Z' }, '2026-06-09')).toBe(false);
        expect(pinShownOn({ created_at: '2026-06-10T08:00:00Z' }, '2026-06-10')).toBe(true);
    });
});
