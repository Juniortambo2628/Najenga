import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { useMemo } from 'react';
import DashboardPage from '@/Components/DashboardPage';
import EmptyState from '@/Components/EmptyState';
import useActiveProjectId from '@/Hooks/useActiveProjectId';
import useRole from '@/Hooks/useRole';
import useAction, { visit } from '@/Hooks/useAction';
import { rootBreadcrumbs } from '@/Config/navigation';
import { formatCurrency } from '@/Config/currencies';
import formatDate, { shortDate } from '@/Utils/formatDate';

/** "23 Nov – 29 Nov 2026". */
export const weekLabel = (start, end) => `${shortDate(start)} – ${formatDate(end)}`;

/**
 * Weekly reports: each week's facts per zone from the records, written up
 * by Claude, for the switcher's project (or every project).
 */
export default function ReportsIndex({ reports = [], projects = [], thisWeek }) {
    const [activeId] = useActiveProjectId();
    const project = projects.find((p) => String(p.id) === String(activeId)) ?? null;
    const { canEdit } = useRole(project?.id);
    const shown = useMemo(() => (project ? reports.filter((r) => r.project_id === project.id) : reports), [reports, project]);
    const names = Object.fromEntries(projects.map((p) => [p.id, p.name]));
    const hasThisWeek = project && shown.some((r) => r.week_start === thisWeek);

    const write = useAction(() => visit('post', route('reports.store'), { project_id: project.id }), { key: () => 'write' });
    const canWrite = project && canEdit;

    return (
        <AuthenticatedLayout>
            <Head title={project ? `${project.name} · Weekly reports` : 'Weekly reports'} />

            <DashboardPage
                hero={{
                    title: 'Weekly reports',
                    subtitle: project
                        ? `Each week of ${project.name}: spending, photos, checkpoints and issues, zone by zone`
                        : 'Each week of your projects. Pick a project in the switcher to write this week\'s.',
                    breadcrumbs: [...rootBreadcrumbs(), { label: 'Weekly reports' }],
                }}
                toolbar={{
                    actions: canWrite
                        ? [{ id: 'write', label: write.pending ? 'Writing...' : hasThisWeek ? 'Write This Week Again' : 'Write This Week\'s Report', icon: 'fa-pen-to-square', onClick: () => write.run(), variant: 'primary', disabled: write.pending }]
                        : [],
                }}
            >
                {shown.length === 0 ? (
                    <EmptyState
                        icon="fa-newspaper"
                        title="No reports yet"
                        message={project ? 'Write this week\'s report: the week\'s spending, photos, checkpoints and issues, zone by zone, to send to everyone on the project.' : 'Pick a project in the switcher to write its weekly report.'}
                        action={canWrite ? { label: 'Write This Week\'s Report', onClick: () => write.run() } : undefined}
                    />
                ) : (
                    <ul className="space-y-3">
                        {shown.map((r) => (
                            <li key={r.id}>
                                <Link href={route('reports.show', r.id)} className="panel group block p-5 transition hover:border-rose-300/30 focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60">
                                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                                        <h3 className="text-lg font-semibold text-white group-hover:text-rose-100">{weekLabel(r.week_start, r.week_end)}</h3>
                                        <span className="text-xs text-white/50">
                                            {[!project && names[r.project_id], r.sent_at ? `Sent ${shortDate(r.sent_at)}` : 'Not sent'].filter(Boolean).join(' · ')}
                                        </span>
                                    </div>
                                    {r.overall && <p className="mt-2 line-clamp-2 text-sm text-white/70">{r.overall}</p>}
                                    <p className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-white/50">
                                        <span><i aria-hidden="true" className="fas fa-wallet mr-1" />{formatCurrency(r.totals.spent ?? 0, r.currency)}</span>
                                        <span><i aria-hidden="true" className="fas fa-clipboard-check mr-1" />{r.totals.checkpoints_signed_off ?? 0} signed off</span>
                                        <span><i aria-hidden="true" className="fas fa-images mr-1" />{r.totals.photos ?? 0} photos</span>
                                        <span><i aria-hidden="true" className="fas fa-triangle-exclamation mr-1" />{r.totals.issues_open ?? 0} open issues</span>
                                    </p>
                                </Link>
                            </li>
                        ))}
                    </ul>
                )}
            </DashboardPage>
        </AuthenticatedLayout>
    );
}
