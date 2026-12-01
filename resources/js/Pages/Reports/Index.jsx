import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { useMemo } from 'react';
import DashboardPage from '@/Components/DashboardPage';
import EmptyState from '@/Components/EmptyState';
import Button from '@/Components/Button';
import useActiveProjectId from '@/Hooks/useActiveProjectId';
import useRole from '@/Hooks/useRole';
import useAction, { visit } from '@/Hooks/useAction';
import { rootBreadcrumbs } from '@/Config/navigation';
import { formatCurrency } from '@/Config/currencies';
import { shortDate, weekLabel } from '@/Utils/formatDate';

function ReportList({ reports, thisWeek }) {
    return (
        <ul className="space-y-3">
            {reports.map((r) => (
                <li key={r.id}>
                    <Link href={route('reports.show', r.id)} className="panel group block p-5 transition hover:border-rose-300/30 focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60">
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                            <h3 className="text-lg font-semibold text-white group-hover:text-rose-100">
                                {weekLabel(r.week_start, r.week_end)}
                                {r.week_start === thisWeek && <span className="ml-2 text-sm font-normal text-amber-300">so far</span>}
                            </h3>
                            <span className="text-xs text-white/50">
                                {r.sent_at ? `Sent ${shortDate(r.sent_at)}` : `Not sent yet${r.counted_at ? ` · counted ${shortDate(r.counted_at)}` : ''}`}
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
    );
}

/**
 * Weekly reports: each week's facts per zone from the records, written up
 * by Claude, for the switcher's project (or every project).
 */
export default function ReportsIndex({ reports = [], projects = [], automatic = [], thisWeek, lastWeek }) {
    const [activeId] = useActiveProjectId();
    const project = projects.find((p) => String(p.id) === String(activeId)) ?? null;
    const { canEdit, canManage } = useRole(project?.id);
    const isAutomatic = project && automatic.includes(project.id);
    const shown = useMemo(() => (project ? reports.filter((r) => r.project_id === project.id) : reports), [reports, project]);
    const has = (week) => project && shown.some((r) => r.week_start === week);

    // Last week is the whole week; this week is only what's happened so far.
    const write = useAction((week) => visit('post', route('reports.store'), { project_id: project.id, week }), {
        confirm: (week) => (has(week) ? (week === thisWeek
            ? { title: 'Count this week again?', message: 'This week so far is counted again from the records, and written up again.', confirmLabel: 'Count Again' }
            : { title: 'Write last week again?', message: 'The facts are worked out again from the records, and written up again.', confirmLabel: 'Write Again' }) : undefined),
        key: (week) => week,
    });
    const canWrite = project && canEdit;
    const toggle = useAction(() => visit('patch', route('reports.automatic', project.id), { auto: !isAutomatic }), {
        confirm: () => (isAutomatic ? undefined : {
            title: 'Send each Monday by itself?',
            message: 'Every Monday morning last week\'s report is written and sent to everyone on the project: in Najenga, by email, and on WhatsApp.',
            confirmLabel: 'Send each Monday',
        }),
        key: () => 'auto',
    });

    return (
        <AuthenticatedLayout>
            <Head title={project ? `${project.name} · Weekly Reports` : 'Weekly Reports'} />

            <DashboardPage
                hero={{
                    title: 'Weekly Reports',
                    subtitle: project
                        ? `Each week of ${project.name}: spending, photos, checkpoints and issues, zone by zone`
                        : 'Each week of your projects. Pick a project in the switcher to write its report.',
                    breadcrumbs: [...rootBreadcrumbs(), { label: 'Weekly Reports' }],
                }}
                toolbar={{
                    actions: canWrite
                        ? [
                            { id: 'last', label: write.isPending(lastWeek) ? 'Writing...' : has(lastWeek) ? 'Write Last Week Again' : 'Write Last Week\'s Report', icon: 'fa-pen-to-square', onClick: () => write.run(lastWeek), variant: 'primary', disabled: write.pending },
                            { id: 'this', label: write.isPending(thisWeek) ? 'Counting...' : 'This Week So Far', icon: 'fa-hourglass-half', onClick: () => write.run(thisWeek), disabled: write.pending },
                        ]
                        : [],
                }}
            >
                {project && (canManage || isAutomatic) && (
                    <div className="panel mb-6 flex flex-wrap items-center gap-3 p-4">
                        <i aria-hidden="true" className={`fas fa-calendar-week ${isAutomatic ? 'text-emerald-400' : 'text-rose-300'}`} />
                        <p className="min-w-0 flex-1 text-sm text-white/70">
                            {isAutomatic
                                ? 'Each Monday morning, last week\'s report is written and sent to everyone on the project.'
                                : 'Reports are written and sent by hand. They can go out by themselves each Monday morning instead.'}
                        </p>
                        {canManage && (
                            <Button type="button" variant={isAutomatic ? 'secondary' : 'primary'} onClick={() => toggle.run()} disabled={toggle.pending}>
                                {isAutomatic ? 'Stop Sending Each Monday' : 'Send Each Monday'}
                            </Button>
                        )}
                    </div>
                )}
                {shown.length === 0 ? (
                    <EmptyState
                        icon="fa-newspaper"
                        title="No reports yet"
                        message={project ? 'Write last week\'s report: its spending, photos, checkpoints and issues, zone by zone, to send to everyone on the project.' : 'Pick a project in the switcher to write its weekly report.'}
                        action={canWrite ? { label: 'Write Last Week\'s Report', onClick: () => write.run(lastWeek) } : undefined}
                    />
                ) : project ? (
                    <ReportList reports={shown} thisWeek={thisWeek} />
                ) : (
                    <div className="space-y-8">
                        {projects.map((p) => ({ project: p, reports: shown.filter((r) => r.project_id === p.id) })).filter((g) => g.reports.length > 0).map(({ project: p, reports: own }) => (
                            <section key={p.id}>
                                <h2 className="mb-4 flex items-center gap-2 text-lg font-bold text-white">
                                    <i aria-hidden="true" className="fas fa-diagram-project text-sm text-rose-300" />
                                    {p.name}
                                </h2>
                                <ReportList reports={own} thisWeek={thisWeek} />
                            </section>
                        ))}
                    </div>
                )}
            </DashboardPage>
        </AuthenticatedLayout>
    );
}
