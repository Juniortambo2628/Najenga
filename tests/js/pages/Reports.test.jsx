import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, act, fireEvent, waitFor } from '@testing-library/react';

const router = vi.hoisted(() => ({ post: vi.fn(), patch: vi.fn(), delete: vi.fn(), get: vi.fn(), reload: vi.fn(), visit: vi.fn(), on: () => () => {} }));
const page = vi.hoisted(() => ({
    props: { auth: { user: { id: 1, role: 'client' }, projects: [{ id: 5, name: 'Karen house', role: 'owner' }] }, flash: {} },
    url: '/reports',
    component: 'Reports/Index',
}));
vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ href, children, ...rest }) => <a href={href} {...rest}>{children}</a>,
    usePage: () => page,
    router,
}));
vi.mock('@/Layouts/AuthenticatedLayout', () => ({ default: ({ children }) => <div>{children}</div> }));

import ReportsIndex from '../../../resources/js/Pages/Reports/Index';
import { weekLabel } from '../../../resources/js/Utils/formatDate';
import ReportShow, { zoneLines } from '../../../resources/js/Pages/Reports/Show';
import { setActiveProjectId } from '../../../resources/js/Utils/activeProject';

const kitchen = {
    key: '1', zone_id: 1, name: 'Kitchen', spent: 12000, expenses: 1, biggest_expenses: [{ title: 'Tiles', amount: 12000 }], photos: 3,
    checkpoints_done: ['Waste pipe', 'Sink centred'], checkpoints_signed_off: ['Waste pipe'], out_of_tolerance: [{ title: 'Sink centred', off_mm: 35, tolerance_mm: 10 }],
    checkpoints_waiting: 1, milestones_finished: [], milestones_next_week: ['First fix'], issues_pinned: ['Socket off'], issues_resolved: 0, issues_open: 1, quiet: false,
};
const garden = { key: '2', zone_id: 2, name: 'Garden', spent: 0, expenses: 0, photos: 0, checkpoints_done: [], checkpoints_signed_off: [], out_of_tolerance: [], checkpoints_waiting: 0, milestones_finished: [], milestones_next_week: [], issues_pinned: [], issues_resolved: 0, issues_open: 0, quiet: true };
const facts = { project: { currency: 'KES' }, week: { start: '2026-11-23', end: '2026-11-29' }, totals: { spent: 12000, photos: 3, checkpoints_signed_off: 1, issues_open: 1, out_of_tolerance: 1, budget: 1000000, spent_to_date: 17000 }, zones: [kitchen, garden] };
const report = { id: 9, project_id: 5, project_name: 'Karen house', week_start: '2026-11-23', week_end: '2026-11-29', facts, summary: null, status: 'facts', error: null, sent_at: null, sent_to: null };

beforeEach(() => act(() => setActiveProjectId(null)));

describe('weekly report facts', () => {
    it('turns a zone\'s week into short lines', () => {
        const lines = zoneLines(kitchen, 'KES');
        expect(lines[0]).toMatch(/^Spent Ksh\s?12,000 over 1 expense, the biggest Tiles/);
        expect(lines).toContain('Signed off: Waste pipe');
        expect(lines).toContain('Outside tolerance: Sink centred, 35 mm off (within 10 mm)');
        expect(lines).toContain('Next week: First fix');
        expect(zoneLines(garden, 'KES')).toEqual([]);
        expect(weekLabel('2026-11-23', '2026-11-29')).toMatch(/Nov 23 – Nov 29, 2026|23 Nov – 29 Nov 2026/);
    });
});

describe('Weekly reports page', () => {
    it('lists the reports and writes last week\'s by default, this week only so far', async () => {
        act(() => setActiveProjectId(5));
        router.post.mockClear();
        const reports = [
            { id: 10, project_id: 5, week_start: '2026-11-23', week_end: '2026-11-29', status: 'facts', overall: null, totals: { spent: 0 }, currency: 'KES', sent_at: null, counted_at: '2026-11-24T06:00:00Z' },
            { id: 9, project_id: 5, week_start: '2026-11-09', week_end: '2026-11-15', status: 'written', overall: 'A busy week.', totals: { spent: 5000, photos: 2, checkpoints_signed_off: 1, issues_open: 0 }, currency: 'KES', sent_at: null },
        ];
        render(<ReportsIndex reports={reports} projects={[{ id: 5, name: 'Karen house', role: 'owner' }]} thisWeek="2026-11-23" lastWeek="2026-11-16" />);
        expect(screen.getByRole('link', { name: /A busy week/ })).toHaveAttribute('href', '/reports/9');
        // The week under way says so, and when it was counted.
        expect(screen.getByRole('link', { name: /so far/ })).toHaveTextContent(/counted/);

        fireEvent.click(screen.getByRole('button', { name: 'Write Last Week\'s Report' }));
        await waitFor(() => expect(router.post).toHaveBeenCalledWith('/reports', { project_id: 5, week: '2026-11-16' }, expect.anything()));
        expect(screen.getByRole('button', { name: 'This Week So Far' })).toBeInTheDocument();
    });
});

describe('A weekly report', () => {
    it('shows the facts per zone, and a quiet zone as quiet', () => {
        render(<ReportShow report={report} recipients={2} can={{ update: true }} />);
        expect(screen.getByRole('heading', { level: 1, name: /Week of/ })).toBeInTheDocument();
        expect(screen.getByText('Outside tolerance: Sink centred, 35 mm off (within 10 mm)')).toBeInTheDocument();
        expect(screen.getByText('A quiet week.')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Send to the Team' })).toBeInTheDocument();
    });

    it('shows Claude\'s write-up, and says while it is being written', () => {
        const written = { ...report, status: 'written', summary: { overall: 'A busy week in the kitchen.', zones: { 1: 'Tiles bought; one checkpoint signed off.' } } };
        const { unmount } = render(<ReportShow report={written} recipients={2} can={{ update: false }} />);
        expect(screen.getByText('A busy week in the kitchen.')).toBeInTheDocument();
        expect(screen.getByText('Tiles bought; one checkpoint signed off.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Send to the Team' })).toBeNull();
        unmount();

        render(<ReportShow report={{ ...report, status: 'writing' }} recipients={2} can={{ update: true }} />);
        expect(screen.getByRole('status')).toHaveTextContent('Claude is writing the week up');
    });
});
