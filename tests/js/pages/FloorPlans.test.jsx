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

import FloorPlansIndex from '../../../resources/js/Pages/FloorPlans/Index';
import FloorPlanShow, { moveOutline, newRoom } from '../../../resources/js/Pages/FloorPlans/Show';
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

        fireEvent.click(screen.getByRole('button', { name: /Store/ }));
        expect(screen.getByLabelText('Name')).toHaveValue('Store');
        expect(screen.getAllByRole('button', { name: /Store: corner/ })).toHaveLength(4);

        fireEvent.click(screen.getByRole('button', { name: 'Add Room' }));
        expect(screen.getByLabelText('Name')).toHaveValue('Room 3');
        expect(screen.getByText('On save, make a zone for each room without one')).toBeInTheDocument();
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
