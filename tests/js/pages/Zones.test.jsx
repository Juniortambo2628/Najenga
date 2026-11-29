import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, act } from '@testing-library/react';

const router = vi.hoisted(() => ({ post: vi.fn(), patch: vi.fn(), delete: vi.fn(), get: vi.fn(), reload: vi.fn(), visit: vi.fn() }));
const page = vi.hoisted(() => ({
    props: { auth: { user: { id: 1, role: 'client' }, projects: [{ id: 5, name: 'Karen house', role: 'owner' }, { id: 6, name: 'Ruiru flats', role: 'viewer' }] }, flash: {} },
    url: '/zones',
    component: 'Zones/Index',
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...rest }) => <a href={href} {...rest}>{children}</a>,
    usePage: () => page,
    useForm: (initial) => ({ data: initial, setData: vi.fn(), errors: {}, processing: false, post: vi.fn(), patch: vi.fn(), reset: vi.fn(), clearErrors: vi.fn(), transform: vi.fn() }),
    router,
}));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({ default: ({ children }) => <div>{children}</div> }));

import ZonesIndex, { zoneTotals } from '../../../resources/js/Pages/Zones/Index';
import ZoneShow from '../../../resources/js/Pages/Zones/Show';
import TimelineShow from '../../../resources/js/Pages/Timeline/Show';
import { checkpointProgress, progressLabel } from '../../../resources/js/Components/ZoneCard';
import { setActiveProjectId } from '../../../resources/js/Utils/activeProject';

const counts = { milestones: 2, milestones_done: 1, checkpoints: 4, checkpoints_signed: 1, expenses: 3, photos: 6, documents: 1 };
const kitchen = { id: 1, project_id: 5, name: 'Kitchen', description: 'Units and plumbing', budget: 400000, spent: 100000, counts };
const garden = { id: 2, project_id: 6, name: 'Garden', budget: null, spent: 0, counts: { ...counts, checkpoints: 0, checkpoints_signed: 0, milestones: 0, milestones_done: 0 } };
const projects = [{ id: 5, name: 'Karen house', role: 'owner', currency: 'KES' }, { id: 6, name: 'Ruiru flats', role: 'viewer', currency: 'KES' }];

beforeEach(() => {
    Object.values(router).forEach((fn) => fn.mockReset());
    act(() => setActiveProjectId(null));
});

describe('zone progress', () => {
    it('counts checkpoints signed off, or milestones when there are none', () => {
        expect(checkpointProgress(counts)).toBe(25);
        expect(checkpointProgress({ checkpoints: 0 })).toBeNull();
        expect(progressLabel(counts)).toBe('1 of 4 checkpoints signed off');
        expect(progressLabel({ milestones: 2, milestones_done: 1 })).toBe('1 of 2 milestones done');
        expect(progressLabel({})).toBe('No milestones yet');
        expect(zoneTotals([kitchen, garden])).toMatchObject({ spent: 100000, budget: 400000, checkpoints: 4, checkpointsSigned: 1 });
    });
});

describe('Zones page', () => {
    it('shows every project\'s zones, project by project, each opening its page', () => {
        render(<ZonesIndex zones={[kitchen, garden]} projects={projects} />);

        expect(screen.getByRole('heading', { level: 2, name: 'Karen house' })).toBeInTheDocument();
        expect(screen.getByRole('heading', { level: 2, name: 'Ruiru flats' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Kitchen/ })).toHaveAttribute('href', '/zones/1');
        expect(screen.getByRole('progressbar', { name: 'Checkpoints signed off for Kitchen' })).toHaveAttribute('aria-valuenow', '25');
    });

    it('shows the switcher\'s project only, and no Add for a viewer', () => {
        act(() => setActiveProjectId(6));
        render(<ZonesIndex zones={[kitchen, garden]} projects={projects} />);

        expect(screen.queryByText('Kitchen')).toBeNull();
        expect(screen.getByText('Garden')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Add Zone' })).toBeNull();
    });

    it('invites the first zone when a project has none', () => {
        act(() => setActiveProjectId(5));
        render(<ZonesIndex zones={[]} projects={projects} />);

        expect(screen.getByText('No zones yet')).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Add Zone' }).length).toBeGreaterThan(0);
    });
});

describe('Zone page', () => {
    it('lists the zone\'s milestones with how far each is', () => {
        render(
            <ZoneShow
                zone={{ ...kitchen, project: { id: 5, name: 'Karen house', currency: 'KES' } }}
                milestones={[{ id: 7, title: 'First fix plumbing', status: 'in_progress', start_date: '2026-12-01', end_date: null, checkpoints: 3, checkpoints_signed: 1 }]}
                can={{ update: true }}
            />,
        );

        expect(screen.getByRole('heading', { level: 1, name: 'Kitchen' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /First fix plumbing/ })).toHaveAttribute('href', '/timeline/7');
        expect(screen.getByText(/1 of 3 checkpoints signed off/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Edit Zone' })).toBeInTheDocument();
    });
});

describe('Milestone checkpoints', () => {
    const timeline = { id: 2, title: 'First fix plumbing', status: 'in_progress', start_date: '2026-12-01', end_date: '2026-12-10', project_id: 5, project: { id: 5, name: 'Karen house' }, zone: { id: 1, name: 'Kitchen' } };
    const checkpoints = [
        { id: 11, title: 'Waste pipe 450 mm from the corner', requires_photo: true, state: 'done', done_by: 'Joseph', done_at: '2026-12-02T10:00:00Z', photo: { id: 4, title: 'Pipe', thumb_url: '/t/4.jpg' } },
        { id: 12, title: 'Pressure tested', requires_photo: false, state: 'pending' },
        { id: 13, title: 'Isolation valve fitted', requires_photo: false, state: 'signed_off', signed_off_by: 'Olive', signed_off_at: '2026-12-03T10:00:00Z' },
    ];

    it('lets the client sign off what the team marked done, and nothing else', () => {
        render(<TimelineShow timeline={timeline} checkpoints={checkpoints} can={{ update: false, sign_off: true }} />);

        expect(screen.getByText('1/3')).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Sign Off' })).toHaveLength(1);
        expect(screen.queryByRole('button', { name: 'Mark Done' })).toBeNull();
        expect(screen.queryByLabelText('Add a checkpoint')).toBeNull();
        expect(screen.getByRole('img', { name: 'Pipe' })).toHaveAttribute('src', '/t/4.jpg');
    });

    it('lets the team mark one done with a photo, reopen and add', () => {
        render(<TimelineShow timeline={timeline} checkpoints={checkpoints} photos={[{ id: 4, title: 'Pipe', thumb_url: '/t/4.jpg' }]} can={{ update: true, sign_off: false }} />);

        expect(screen.queryByRole('button', { name: 'Sign Off' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Reopen Waste pipe 450 mm from the corner' })).toBeInTheDocument();
        expect(screen.getByLabelText('Add a checkpoint')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Mark Done' }));
        expect(screen.getByRole('radio', { name: 'Pipe' })).toBeInTheDocument();
    });

    it('offers the client the stage payment once every checkpoint is signed off', () => {
        const ready = { ...timeline, currency: 'KES', payment: { amount: 120000, released_at: null, blocker: null } };
        const { unmount } = render(<TimelineShow timeline={ready} checkpoints={[]} can={{ update: false, sign_off: true }} />);
        expect(screen.getByText(/Stage payment: Ksh/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Release Payment' })).toBeInTheDocument();
        unmount();

        render(<TimelineShow timeline={{ ...ready, payment: { ...ready.payment, blocker: 'Every checkpoint needs signing off first.' } }} checkpoints={[]} can={{ update: true, sign_off: false }} />);
        expect(screen.getByText('Every checkpoint needs signing off first.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Release Payment' })).toBeNull();
    });
});
