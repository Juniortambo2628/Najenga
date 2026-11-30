import { describe, it, expect } from 'vitest';
import { addDays, daysBetween, outlineArea, pinShownOn, planWidthMetres, progressColour, progressOn, wallHeightFor, wallSegments, wallPieces, openingsInMetres, levelName, LEVELS, DEFAULT_PLAN_WIDTH_M, DOOR_TOP_M, OPENING_WIDTH_M, WALL_HEIGHT_M, WINDOW_SILL_M } from '../../../resources/js/Utils/plan3d';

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

describe('doors, windows and floors', () => {
    const wall = [0, 0, 4, 0];

    it('names the floors', () => {
        expect(levelName(0)).toBe('Ground floor');
        expect(levelName(1)).toBe('First floor');
        expect(levelName(-1)).toBe('Basement');
        expect(levelName(12)).toBe('Floor 12');
        expect(LEVELS[0]).toBe(-1);
    });

    it('leaves a wall whole without openings on it', () => {
        expect(wallPieces(wall, [{ kind: 'door', x: 2, z: 3, width: 0.9 }])).toEqual([{ from: 0, to: 4, bottom: 0, top: WALL_HEIGHT_M }]);
    });

    it('cuts a door with a lintel, and a window with a sill and a lintel', () => {
        const pieces = wallPieces(wall, [{ kind: 'door', x: 1, z: 0.1, width: 1 }, { kind: 'window', x: 3, z: 0, width: 1 }]);
        expect(pieces).toEqual([
            { from: 0, to: 0.5, bottom: 0, top: WALL_HEIGHT_M },
            { from: 0.5, to: 1.5, bottom: DOOR_TOP_M, top: WALL_HEIGHT_M },
            { from: 1.5, to: 2.5, bottom: 0, top: WALL_HEIGHT_M },
            { from: 2.5, to: 3.5, bottom: 0, top: WINDOW_SILL_M },
            { from: 2.5, to: 3.5, bottom: DOOR_TOP_M, top: WALL_HEIGHT_M },
            { from: 3.5, to: 4, bottom: 0, top: WALL_HEIGHT_M },
        ]);
    });

    it('leaves out an opening that overlaps another, and uses the usual width when none is given', () => {
        const pieces = wallPieces(wall, [{ kind: 'door', x: 1, z: 0 }, { kind: 'door', x: 1.2, z: 0 }]);
        expect(pieces.filter((p) => p.bottom === DOOR_TOP_M)).toEqual([{ from: 1 - OPENING_WIDTH_M.door / 2, to: 1 + OPENING_WIDTH_M.door / 2, bottom: DOOR_TOP_M, top: WALL_HEIGHT_M }]);
    });

    it('puts a plan\'s openings in metres', () => {
        const plan = { width: 1000, height: 500, rooms: [], openings: [{ kind: 'window', at: [0.5, 0.5], width_m: null }] };
        expect(openingsInMetres(plan, 10)).toEqual([{ kind: 'window', x: 5, z: 2.5, width: OPENING_WIDTH_M.window }]);
    });
});
