import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, act } from '@testing-library/react';

const router = vi.hoisted(() => ({ post: vi.fn(), patch: vi.fn(), delete: vi.fn(), get: vi.fn(), reload: vi.fn(), visit: vi.fn(), on: () => () => {} }));
const page = vi.hoisted(() => ({
    props: { auth: { user: { id: 1, role: 'client' }, projects: [{ id: 5, name: 'Karen house', role: 'owner' }] }, flash: {} },
    url: '/floor-plans',
    component: 'FloorPlans/Index',
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...rest }) => <a href={href} {...rest}>{children}</a>,
    usePage: () => page,
    useForm: (initial) => ({ data: initial, setData: vi.fn(), errors: {}, processing: false, post: vi.fn(), patch: vi.fn(), reset: vi.fn(), clearErrors: vi.fn() }),
    router,
}));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@/Hooks/useUnsavedChangesGuard', () => ({ default: () => {} }));
vi.mock('@/Components/PlanScene', () => ({ default: ({ date, floors = [] }) => <div data-testid="scene" data-floors={floors.length}>{date}</div> }));

import FloorPlansIndex from '../../../resources/js/Pages/FloorPlans/Index';
import FloorPlanView3d from '../../../resources/js/Pages/FloorPlans/View3d';
import FloorPlanShow, { insideOutline, moveOutline, nearestWall, newRoom, snapToWall } from '../../../resources/js/Pages/FloorPlans/Show';
import PlanMap, { centroid, roomTone } from '../../../resources/js/Components/PlanMap';
import { fitWithin, isPdf } from '../../../resources/js/Utils/planImage';
import { setActiveProjectId } from '../../../resources/js/Utils/activeProject';

const square = (x, y, s = 0.2) => [[x, y], [x + s, y], [x + s, y + s], [x, y + s]];
const kitchen = { id: 1, project_id: 5, name: 'Kitchen', counts: { checkpoints: 4, checkpoints_signed: 1, milestones: 1, milestones_done: 0 } };
const plan = {
    id: 3, project_id: 5, project_name: 'Karen house', title: 'Ground floor', image_url: '/storage/plan.png', width: 1600, height: 1200,
    rooms: [
        { key: 'a', name: 'Kitchen', zone_id: 1, area_m2: 15, outline: square(0.1, 0.1) },
        { key: 'b', name: 'Store', zone_id: null, area_m2: null, outline: square(0.6, 0.6) },
    ],
    read_status: 'idle', read_error: null,
};

beforeEach(() => {
    Object.values(router).forEach((fn) => fn.mockReset?.());
    act(() => setActiveProjectId(null));
});

describe('plan helpers', () => {
    it('sizes, places and colours rooms', () => {
        expect(fitWithin(4800, 3600)).toEqual({ width: 2400, height: 1800 });
        expect(fitWithin(800, 600)).toEqual({ width: 800, height: 600 });
        expect(isPdf({ type: 'application/pdf' })).toBe(true);
        expect(isPdf({ type: 'image/jpeg', name: 'plan.jpg' })).toBe(false);
        expect(centroid(square(0.1, 0.1)).map((v) => v.toFixed(2))).toEqual(['0.20', '0.20']);
        expect(roomTone(null).key).toBe('none');
        expect(roomTone(kitchen).key).toBe('partial');
        expect(roomTone({ counts: { checkpoints: 2, checkpoints_signed: 2 } }).key).toBe('done');
        expect(roomTone({ counts: {} }).key).toBe('unchecked');
    });

    it('keeps a moved room inside the plan, and starts new rooms in the middle', () => {
        expect(moveOutline(square(0.7, 0.7), 0.5, 0.5)).toEqual(square(0.8, 0.8).map(([x, y]) => [Math.round(x * 10000) / 10000, Math.round(y * 10000) / 10000]));
        const room = newRoom(2);
        expect(room.name).toBe('Room 3');
        expect(room.outline).toHaveLength(4);
    });
});

describe('PlanMap', () => {
    it('labels each room, linking rooms in a zone to the zone', () => {
        render(<PlanMap plan={plan} zones={[kitchen]} />);
        expect(screen.getByRole('img', { name: 'Floor plan: Ground floor' })).toHaveAttribute('src', '/storage/plan.png');
        expect(screen.getByRole('link', { name: /Kitchen/ })).toHaveAttribute('href', '/zones/1');
        expect(screen.getByText(/1 of 4 checkpoints signed off/)).toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Store/ })).toBeNull();
    });

    it('shows open pins, each leading to its to-do or photo', () => {
        render(<PlanMap plan={{ ...plan, pins: [
            { id: 7, kind: 'issue', x: 0.15, y: 0.15, body: 'Socket off', resolved: false, task: { id: 40, title: 'Socket off', status: 'open' } },
            { id: 9, kind: 'issue', x: 0.2, y: 0.2, body: 'Fixed thing', resolved: true, task: { id: 41, title: 'Fixed', status: 'done' } },
        ] }} zones={[kitchen]} />);
        expect(screen.getByRole('link', { name: 'Issue: Socket off' })).toHaveAttribute('href', '/tasks');
        expect(screen.queryByRole('link', { name: /Fixed thing/ })).toBeNull();
    });
});

describe('Floor plans page', () => {
    it('lists the plans and invites the first one', () => {
        const { unmount } = render(<FloorPlansIndex plans={[plan]} projects={[{ id: 5, name: 'Karen house', role: 'owner' }]} />);
        expect(screen.getByRole('link', { name: /Ground floor/ })).toHaveAttribute('href', '/floor-plans/3');
        expect(screen.getByRole('heading', { level: 2, name: 'Karen house' })).toBeInTheDocument();
        expect(screen.getByText('2 rooms')).toBeInTheDocument();
        unmount();

        render(<FloorPlansIndex plans={[]} projects={[{ id: 5, name: 'Karen house', role: 'owner' }]} />);
        expect(screen.getByText('No floor plans yet')).toBeInTheDocument();
    });
});

describe('Floor plan editor', () => {
    it('lets an editor pick a room, link it to a zone and add rooms', () => {
        render(<FloorPlanShow plan={plan} zones={[kitchen]} can={{ update: true, read: true }} />);
        expect(screen.getByRole('button', { name: 'Read Rooms' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Rooms' }));
        fireEvent.click(screen.getByRole('button', { name: /Store/ }));
        expect(screen.getByLabelText('Name')).toHaveValue('Store');
        expect(screen.getAllByRole('button', { name: /Store: corner/ })).toHaveLength(4);

        fireEvent.click(screen.getByRole('button', { name: 'Add Room' }));
        expect(screen.getByLabelText('Name')).toHaveValue('Room 3');
        expect(screen.getByText('On save, make a zone for each room without one')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Move (arrow keys): Room 3, the whole room' })).toBeInTheDocument();
    });

    const pins = [
        { id: 7, kind: 'issue', x: 0.15, y: 0.15, body: 'Socket off the drawing', room_key: 'a', zone_id: 1, resolved: false, task: { id: 40, title: 'Socket off the drawing', status: 'open' }, photo: null },
        { id: 8, kind: 'note', x: 0.9, y: 0.9, body: 'Septic tank', room_key: null, zone_id: null, resolved: false, task: null, photo: null },
    ];

    it('shows the pins by room, and opens a pin with its to-do', () => {
        render(<FloorPlanShow plan={{ ...plan, pins }} zones={[kitchen]} can={{ update: true, read: false }} />);
        expect(screen.getByRole('button', { name: 'Pins', pressed: true })).toBeInTheDocument();
        expect(screen.getByText('Not in a room')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Issue: Socket off the drawing' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Note: Septic tank' }));
        expect(screen.getByRole('button', { name: /Mark Done/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Remove pin/ })).toBeInTheDocument();
    });

    it('opens the pin dialog where the plan is clicked', () => {
        render(<FloorPlanShow plan={{ ...plan, pins }} zones={[kitchen]} can={{ update: true, read: false }} />);
        fireEvent.click(screen.getByRole('img', { name: 'Floor plan: Ground floor' }));
        expect(screen.getByRole('heading', { name: 'Pin on the plan' })).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: /Issue/ })).toHaveAttribute('aria-checked', 'true');
    });

    it('pins from the keyboard: aim with the arrows, Enter opens the dialog', () => {
        render(<FloorPlanShow plan={{ ...plan, pins }} zones={[kitchen]} can={{ update: true, read: false }} />);
        const area = screen.getByRole('application', { name: /arrow keys/ });
        fireEvent.focus(area);
        expect(document.getElementById('plan-aim-status')).toHaveTextContent('50% across, 50% down, in no room');
        for (let i = 0; i < 4; i += 1) fireEvent.keyDown(area, { key: 'ArrowLeft', shiftKey: true });
        for (let i = 0; i < 4; i += 1) fireEvent.keyDown(area, { key: 'ArrowUp', shiftKey: true });
        expect(document.getElementById('plan-aim-status')).toHaveTextContent('in Kitchen');
        fireEvent.keyDown(area, { key: 'Enter' });
        expect(screen.getByRole('heading', { name: 'Pin on the plan' })).toBeInTheDocument();
    });

    it('tells whether a point is inside a room', () => {
        expect(insideOutline([0.2, 0.2], square(0.1, 0.1))).toBe(true);
        expect(insideOutline([0.5, 0.5], square(0.1, 0.1))).toBe(false);
    });

    it('adds a door on the nearest wall, then moves, changes and removes it', () => {
        render(<FloorPlanShow plan={{ ...plan, pins, openings: [] }} zones={[kitchen]} can={{ update: true, read: false }} />);
        fireEvent.click(screen.getByRole('button', { name: 'Doors & windows' }));
        expect(screen.getByText(/^No doors or windows yet\. Choose Door or Window/)).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: 'Door' })).toHaveAttribute('aria-checked', 'true');

        const area = screen.getByRole('application', { name: /add a door or window/ });
        fireEvent.focus(area);
        // To the kitchen's top wall (y 0.1): left 30%, up 39%.
        for (let i = 0; i < 6; i += 1) fireEvent.keyDown(area, { key: 'ArrowLeft', shiftKey: true });
        for (let i = 0; i < 8; i += 1) fireEvent.keyDown(area, { key: 'ArrowUp', shiftKey: true });
        fireEvent.keyDown(area, { key: 'ArrowDown' });
        fireEvent.keyDown(area, { key: 'Enter' });

        expect(screen.getByText('Door 1 · Kitchen')).toBeInTheDocument();
        fireEvent.change(screen.getByLabelText('Width (m)'), { target: { value: '1.2' } });
        fireEvent.change(screen.getByLabelText('Kind'), { target: { value: 'window' } });
        const marker = screen.getByRole('button', { name: /^Window 1/ });
        fireEvent.keyDown(marker, { key: 'ArrowRight' });
        expect(screen.getByRole('button', { name: 'Save' })).not.toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Save' }));
        const sent = router.patch.mock.calls[0][1];
        expect(sent.openings).toEqual([{ key: null, kind: 'window', at: [0.205, 0.1], width_m: 1.2 }]);
        expect(sent.level).toBe(0);

        fireEvent.keyDown(marker, { key: 'Delete' });
        expect(screen.getByText(/^No doors or windows yet\. Choose Door or Window/)).toBeInTheDocument();
    });

    it('shows what the server says is wrong with a door or window', async () => {
        router.patch.mockImplementation((url, data, options) => options.onError({ 'openings.0.width_m': 'The width must be between 0.3 and 6 metres.' }));
        const openings = [{ key: 'd1', kind: 'door', at: [0.2, 0.1], width_m: 9 }];
        render(<FloorPlanShow plan={{ ...plan, pins, openings }} zones={[kitchen]} can={{ update: true, read: false }} />);
        fireEvent.click(screen.getByRole('button', { name: 'Doors & windows' }));
        fireEvent.click(screen.getByRole('button', { name: /^Door 1 \(/ }));
        fireEvent.change(screen.getByLabelText('Width (m)'), { target: { value: '8' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save' }));
        expect(await screen.findByText('The width must be between 0.3 and 6 metres.')).toBeInTheDocument();
        expect(screen.getByLabelText('Width (m)')).toHaveAttribute('aria-invalid', 'true');
    });

    it('snaps a point to the nearest wall when one is close', () => {
        const rooms = [{ key: 'a', name: 'Kitchen', outline: square(0.1, 0.1) }];
        expect(snapToWall([0.2, 0.11], rooms, 1)).toEqual([0.2, 0.1]);
        expect(snapToWall([0.2, 0.2], rooms, 1)).toEqual([0.2, 0.2]);
        expect(nearestWall([0.29, 0.25], rooms, 1).room.name).toBe('Kitchen');
    });

    it('saves the floor the plan is on', () => {
        render(<FloorPlanShow plan={{ ...plan, pins }} zones={[kitchen]} can={{ update: true, read: false }} />);
        fireEvent.click(screen.getByRole('button', { name: 'Rooms' }));
        fireEvent.change(screen.getByLabelText('Floor'), { target: { value: '1' } });
        fireEvent.click(screen.getByRole('button', { name: 'Save' }));
        expect(router.patch.mock.calls[0][1].level).toBe(1);
    });

    it('says while the rooms are read, or why they could not be', () => {
        const { unmount } = render(<FloorPlanShow plan={{ ...plan, read_status: 'reading' }} zones={[]} can={{ update: true, read: true }} />);
        expect(screen.getByRole('status')).toHaveTextContent('Reading the rooms from the plan');
        unmount();

        render(<FloorPlanShow plan={{ ...plan, read_status: 'failed', read_error: 'Claude is busy right now. Try again in a minute.' }} zones={[]} can={{ update: true, read: false }} />);
        expect(screen.getByRole('alert')).toHaveTextContent('Claude is busy');
        expect(screen.queryByRole('button', { name: 'Read Rooms' })).toBeNull();
    });

    it('shows a viewer the rooms without editing', () => {
        render(<FloorPlanShow plan={plan} zones={[kitchen]} can={{ update: false, read: true }} />);
        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
        expect(screen.queryByRole('button', { name: 'Add Room' })).toBeNull();
    });
});

describe('3D view', () => {
    const zones = [{ id: 1, name: 'Kitchen', checkpoints: ['2026-06-12', null], milestones: [] }];
    const range = { start: '2026-06-01', end: '2026-07-01', today: '2026-06-20' };

    it('opens on today, with each zone measured on the day', async () => {
        render(<FloorPlanView3d plan={plan} zones={zones} range={range} />);
        expect(await screen.findByTestId('scene')).toHaveTextContent('2026-06-20');
        expect(screen.getByRole('progressbar', { name: 'Kitchen: how far it was on the day' })).toHaveAttribute('aria-valuenow', '50');
        expect(screen.getByRole('button', { name: 'Today' })).toBeDisabled();
    });

    it('stacks the project\'s other floors when asked', async () => {
        const upstairs = { ...plan, id: 4, title: 'First floor', level: 1, rooms: [{ key: 'u', name: 'Bed 3', zone_id: 1, area_m2: null, outline: square(0.1, 0.1) }], pins: [] };
        render(<FloorPlanView3d plan={{ ...plan, level: 0 }} floors={[upstairs]} zones={zones} range={range} />);
        expect(await screen.findByTestId('scene')).toHaveAttribute('data-floors', '0');
        expect(screen.getByRole('button', { name: 'Ground floor', pressed: true })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'All 2 floors' }));
        expect(screen.getByTestId('scene')).toHaveAttribute('data-floors', '1');
        expect(screen.getByText('Kitchen, Bed 3 (First floor)')).toBeInTheDocument();
    });

    it('moves the day with the slider', async () => {
        render(<FloorPlanView3d plan={plan} zones={zones} range={range} />);
        fireEvent.change(screen.getByLabelText('Date'), { target: { value: '5' } });
        expect(await screen.findByTestId('scene')).toHaveTextContent('2026-06-06');
        expect(screen.getByRole('progressbar', { name: 'Kitchen: how far it was on the day' })).toHaveAttribute('aria-valuenow', '0');
        expect(screen.getByRole('button', { name: 'Today' })).not.toBeDisabled();
    });
});
