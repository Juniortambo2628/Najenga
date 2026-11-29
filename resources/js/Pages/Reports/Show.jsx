import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import DetailPage from '@/Components/DetailPage';
import useAction, { visit } from '@/Hooks/useAction';
import { formatCurrency, formatCurrencyCompact } from '@/Config/currencies';
import formatDate, { shortDate } from '@/Utils/formatDate';
import { weekLabel } from '@/Pages/Reports/Index';

const list = (items) => items.join('; ');

/** A zone's facts for the week, as short lines. */
export function zoneLines(zone, currency) {
    const lines = [];
    if (zone.expenses) lines.push(`Spent ${formatCurrency(zone.spent, currency)} over ${zone.expenses} expense${zone.expenses === 1 ? '' : 's'}${zone.biggest_expenses?.length ? `, the biggest ${zone.biggest_expenses[0].title} (${formatCurrency(zone.biggest_expenses[0].amount, currency)})` : ''}`);
    if (zone.photos) lines.push(`${zone.photos} photo${zone.photos === 1 ? '' : 's'}`);
    if (zone.checkpoints_signed_off?.length) lines.push(`Signed off: ${list(zone.checkpoints_signed_off)}`);
    if (zone.checkpoints_done?.length) lines.push(`Marked done: ${list(zone.checkpoints_done)}`);
    if (zone.checkpoints_waiting) lines.push(`${zone.checkpoints_waiting} checkpoint${zone.checkpoints_waiting === 1 ? '' : 's'} waiting for sign-off`);
    zone.out_of_tolerance?.forEach((c) => lines.push(`Outside tolerance: ${c.title}, ${c.off_mm} mm off (within ${c.tolerance_mm} mm)`));
    if (zone.milestones_finished?.length) lines.push(`Finished: ${list(zone.milestones_finished)}`);
    if (zone.issues_pinned?.length) lines.push(`Issues pinned: ${list(zone.issues_pinned)}`);
    if (zone.issues_resolved) lines.push(`${zone.issues_resolved} issue${zone.issues_resolved === 1 ? '' : 's'} resolved`);
    if (zone.issues_open) lines.push(`${zone.issues_open} issue${zone.issues_open === 1 ? '' : 's'} open`);
    if (zone.milestones_next_week?.length) lines.push(`Next week: ${list(zone.milestones_next_week)}`);
    return lines;
}

/** One week of a project: Claude's write-up where there is one, and the facts per zone beneath. */
export default function ReportShow({ report, recipients = 0, can = {} }) {
    const { facts, summary } = report;
    const currency = facts.project?.currency ?? 'KES';
    const totals = facts.totals ?? {};
    const writing = report.status === 'writing';

    // While Claude writes, look again every few seconds.
    useEffect(() => {
        if (!writing) return undefined;
        const timer = setInterval(() => router.reload({ only: ['report'] }), 4000);
        return () => clearInterval(timer);
    }, [writing]);

    const send = useAction(() => visit('post', route('reports.send', report.id)), {
        confirm: {
            title: 'Send the report?',
            message: `To the ${recipients} ${recipients === 1 ? 'person' : 'people'} on the project: in Najenga, by email, and on WhatsApp to those who wrote to it in the last day.`,
            confirmLabel: 'Send report',
        },
        key: () => 'send',
    });
    const again = useAction(() => visit('post', route('reports.store'), { project_id: report.project_id, week: report.week_start }), {
        confirm: { title: 'Write this week again?', message: 'The facts are worked out again from the records, and written up again.', confirmLabel: 'Write again' },
        key: () => 'again',
    });

    return (
        <AuthenticatedLayout>
            <DetailPage
                title={`Week of ${shortDate(report.week_start)}`}
                subtitle={report.project_name}
                parent={{ label: 'Weekly reports', href: route('reports.index') }}
                summary={[
                    { label: 'Spent this week', value: formatCurrencyCompact(totals.spent ?? 0, currency), icon: 'fa-wallet', hint: totals.budget ? `${formatCurrency(totals.spent_to_date, currency)} of ${formatCurrency(totals.budget, currency)} to date` : undefined },
                    { label: 'Signed off', value: totals.checkpoints_signed_off ?? 0, icon: 'fa-clipboard-check', hint: 'Checkpoints this week' },
                    { label: 'Photos', value: totals.photos ?? 0, icon: 'fa-images' },
                    { label: 'Open issues', value: totals.issues_open ?? 0, icon: 'fa-triangle-exclamation', hint: totals.out_of_tolerance ? `${totals.out_of_tolerance} outside tolerance` : undefined },
                ]}
                main={{ title: 'The week', icon: 'fa-newspaper' }}
                details={{
                    title: 'Report',
                    icon: 'fa-newspaper',
                    rows: [
                        { label: 'Week', value: weekLabel(report.week_start, report.week_end) },
                        { label: 'Written up', value: report.status === 'written' ? 'By Claude, from the facts' : writing ? 'Being written' : 'Facts only' },
                        { label: 'Sent', value: report.sent_at ? `${formatDate(report.sent_at)}, to ${report.sent_to} ${report.sent_to === 1 ? 'person' : 'people'}` : 'Not yet' },
                    ],
                }}
                actions={[
                    can.update && { id: 'send', label: send.pending ? 'Sending...' : report.sent_at ? 'Send Again' : 'Send to the Team', icon: 'fa-paper-plane', onClick: () => send.run(), variant: 'primary', disabled: writing || send.pending },
                    can.update && { id: 'again', label: 'Write Again', icon: 'fa-rotate', onClick: () => again.run(), disabled: writing },
                    { id: 'print', label: 'Print', icon: 'fa-print', onClick: () => window.print() },
                ].filter(Boolean)}
            >
                <div className="space-y-6">
                    {writing && (
                        <p role="status" className="rounded-xl border border-white/10 bg-white/5 p-3 text-sm text-white/70">
                            <i aria-hidden="true" className="fas fa-spinner fa-spin mr-2" />Claude is writing the week up from the facts below. It appears here when it's done, usually within a minute.
                        </p>
                    )}
                    {report.status === 'failed' && report.error && (
                        <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-200">{report.error} The facts below are complete.</p>
                    )}
                    {summary?.overall && <p className="whitespace-pre-wrap text-base leading-relaxed text-gray-200">{summary.overall}</p>}

                    {(facts.zones ?? []).map((zone) => {
                        const lines = zoneLines(zone, currency);
                        const text = summary?.zones?.[zone.key];
                        return (
                            <section key={zone.key}>
                                <h3 className="flex items-center gap-2 text-sm font-semibold text-white">
                                    <i aria-hidden="true" className="fas fa-border-all text-xs text-rose-300" />
                                    {zone.name}
                                </h3>
                                {text && <p className="mt-1.5 text-sm leading-relaxed text-gray-300">{text}</p>}
                                {lines.length > 0 ? (
                                    <ul className="mt-2 list-disc space-y-1 pl-5 text-sm text-white/60">
                                        {lines.map((line) => <li key={line}>{line}</li>)}
                                    </ul>
                                ) : (
                                    !text && <p className="mt-1.5 text-sm text-white/50">A quiet week.</p>
                                )}
                            </section>
                        );
                    })}
                </div>
            </DetailPage>
        </AuthenticatedLayout>
    );
}
