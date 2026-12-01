import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent } from '@testing-library/react';

const router = vi.hoisted(() => ({ post: vi.fn(), patch: vi.fn(), delete: vi.fn(), get: vi.fn(), reload: vi.fn(), visit: vi.fn() }));
const page = vi.hoisted(() => ({ props: { auth: { user: { id: 1, role: 'client' }, projects: [{ id: 5, name: 'Karen house', role: 'owner' }] }, flash: {} }, url: '/tasks', component: 'Tasks/Index' }));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...rest }) => <a href={href} {...rest}>{children}</a>,
    usePage: () => page,
    useForm: (initial) => ({ data: initial, setData: vi.fn(), errors: {}, processing: false, post: vi.fn(), patch: vi.fn(), clearErrors: vi.fn(), transform: vi.fn() }),
    router,
}));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({ default: ({ children }) => <div>{children}</div> }));
vi.mock('@/Components/CommentsSection', () => ({ default: () => <div>comments</div> }));

import Tasks from '../../../resources/js/Pages/Tasks/Index';
import Calendar from '../../../resources/js/Pages/Calendar/Index';

const can = { update: true, complete: true };
const tasks = [
    { id: 1, project_id: 5, project_name: 'Karen house', title: 'Order cement', due_on: '2026-12-01', due_time: null, status: 'open', priority: 'high', source: 'manual', can, assigned_to_me: true, comments_count: 2 },
    { id: 2, project_id: 5, project_name: 'Karen house', title: 'Pay the mason', due_on: '2026-12-03', due_time: '16:00', status: 'open', priority: 'normal', source: 'manual', can },
    { id: 3, project_id: 5, project_name: 'Karen house', title: 'Get the permit', due_on: '2026-11-20', status: 'done', priority: 'normal', source: 'manual', can },
];
const suggestions = [{ id: 9, project_id: 5, kind: 'flight', as_event: true, title: 'Flight KQ 610 NBO → MBA', due_on: '2026-12-31', due_time: '18:00:00', project: { name: 'Karen house' } }];

beforeEach(() => Object.values(router).forEach((fn) => fn.mockReset()));

describe('To-dos', () => {
    it('groups the open to-dos by when they are due and ticks one off', () => {
        render(<Tasks tasks={tasks} projects={[{ id: 5, name: 'Karen house', role: 'owner' }]} members={{ 5: [] }} suggestions={suggestions} today="2026-12-02" />);

        expect(screen.getByText('Order cement')).toBeInTheDocument();
        expect(screen.queryByText('Get the permit')).not.toBeInTheDocument();
        expect(screen.getAllByText('2 open · 1 overdue · 1 suggested').length).toBeGreaterThan(0);

        fireEvent.click(screen.getByRole('button', { name: 'Tick off "Pay the mason"' }));
        expect(router.post).toHaveBeenCalledWith('/tasks/2/toggle', {}, expect.any(Object));
    });

    it('adds a suggested flight to the calendar', () => {
        render(<Tasks tasks={tasks} projects={[{ id: 5, name: 'Karen house', role: 'owner' }]} members={{ 5: [] }} suggestions={suggestions} today="2026-12-02" />);

        fireEvent.click(screen.getAllByText('Suggested')[0]);
        fireEvent.click(screen.getByRole('button', { name: /Add to calendar/ }));
        expect(router.post).toHaveBeenCalledWith('/task-suggestions/9/accept', { project_id: 5 }, expect.any(Object));
    });

    it('says on the list itself that to-dos were found in uploads, and opens them', () => {
        render(<Tasks tasks={tasks} projects={[{ id: 5, name: 'Karen house', role: 'owner' }]} members={{ 5: [] }} suggestions={suggestions} today="2026-12-02" />);

        expect(screen.getByText(/1 to-do was found in your uploads/)).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Review Suggestions' }));
        expect(screen.getByRole('button', { name: /Add to calendar/ })).toBeInTheDocument();
        expect(screen.queryByText(/was found in your uploads/)).toBeNull();
    });
});

describe('Calendar', () => {
    it('shows the month with its meetings, to-dos and phases, and the day on a click', () => {
        render(
            <Calendar
                month="2026-12"
                today="2026-12-02"
                range={{ from: '2026-11-30', to: '2027-01-03' }}
                events={[{ id: 4, project_id: 5, kind: 'site_visit', title: 'Site visit with the engineer', date: '2026-12-10', start_time: '10:30', end_time: '11:30', all_day: false, attendees: [{ id: 1, name: 'Olive', response: 'accepted' }], my_response: 'accepted', can_update: true }]}
                tasks={[{ id: 2, project_id: 5, title: 'Pay the mason', date: '2026-12-10', time: '16:00', status: 'open' }]}
                phases={[{ id: 7, project_id: 5, title: 'Roofing', start: '2026-12-01', end: '2026-12-02' }]}
                projects={[{ id: 5, name: 'Karen house', role: 'owner' }]}
                members={{ 5: [] }}
                google={{ available: false }}
            />,
        );

        expect(screen.getAllByText('December 2026').length).toBeGreaterThan(0);
        fireEvent.click(screen.getByRole('button', { name: 'Thursday 10 December, 2 items' }));
        expect(screen.getAllByText('Site visit with the engineer').length).toBeGreaterThan(1);
        expect(screen.getByRole('link', { name: /Add to my calendar/ })).toHaveAttribute('href', '/events/4/ics');

        fireEvent.click(screen.getByRole('button', { name: /Can't go/ }));
        expect(router.post).toHaveBeenCalledWith('/events/4/respond', { response: 'declined' }, expect.any(Object));
    });
});
