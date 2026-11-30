import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Link } from '@inertiajs/react';
import { useState } from 'react';
import DetailPage, { DetailText } from '@/Components/DetailPage';
import StatusBadge from '@/Components/StatusBadge';
import ZoneFormModal from '@/Components/ZoneFormModal';
import { ProgressBar, progressLabel } from '@/Components/ZoneCard';
import PlanMap from '@/Components/PlanMap';
import { PinRow } from '@/Components/PlanPins';
import { budgetUse } from '@/Components/BudgetBar';
import useAction, { visit } from '@/Hooks/useAction';
import { formatCurrency, formatCurrencyCompact } from '@/Config/currencies';
import { shortDate } from '@/Utils/formatDate';
import titleCase from '@/Utils/titleCase';

function Section({ title, icon, href, linkLabel, children }) {
    return (
        <section>
            <div className="mb-3 flex items-center justify-between gap-3">
                <h3 className="flex items-center gap-2 text-sm font-semibold text-white">
                    <i aria-hidden="true" className={`fas ${icon} text-xs text-rose-300`} />
                    {title}
                </h3>
                {href && (
                    <Link href={href} className="text-sm text-[#DC143C] hover:text-white">
                        {linkLabel}
                    </Link>
                )}
            </div>
            {children}
        </section>
    );
}

/** One zone: its milestones and how far each is, then its latest photos, expenses and documents. */
export default function ZoneShow({ zone, plan = null, planZones = [], pins = [], milestones = [], tasks = [], photos = [], expenses = [], documents = [], can = {} }) {
    const [editing, setEditing] = useState(false);
    const currency = zone.project.currency;
    const { percent, over } = budgetUse(zone);
    const { counts } = zone;

    const remove = useAction(() => visit('delete', route('zones.destroy', zone.id)), {
        confirm: {
            title: `Delete "${zone.name}"?`,
            message: 'Its milestones, expenses, photos and documents stay in the project, without a zone.',
            confirmLabel: 'Delete zone',
        },
        key: () => 'delete',
    });

    return (
        <AuthenticatedLayout>
            <DetailPage
                title={zone.name}
                subtitle={zone.project.name}
                parent={{ label: 'Zones', href: route('zones.index') }}
                summary={[
                    {
                        label: 'Spent',
                        value: formatCurrencyCompact(zone.spent, currency),
                        icon: 'fa-wallet',
                        hint: zone.budget ? `${percent}% of ${formatCurrency(zone.budget, currency)}${over ? ', over' : ''}` : 'No budget set',
                    },
                    { label: 'Milestones done', value: `${counts.milestones_done}/${counts.milestones}`, icon: 'fa-flag' },
                    { label: 'Checkpoints signed off', value: `${counts.checkpoints_signed}/${counts.checkpoints}`, icon: 'fa-clipboard-check' },
                    { label: 'Photos', value: counts.photos, icon: 'fa-images' },
                ]}
                main={{ title: 'In this zone', icon: 'fa-border-all' }}
                details={{
                    title: 'Zone',
                    icon: 'fa-border-all',
                    rows: [
                        { label: 'Project', value: zone.project.name },
                        { label: 'Budget', value: zone.budget ? formatCurrency(zone.budget, currency) : 'Not set' },
                        { label: 'Spent', value: formatCurrency(zone.spent, currency) },
                        { label: 'Progress', value: progressLabel(counts) },
                    ],
                    content: <DetailText title="Description">{zone.description}</DetailText>,
                }}
                actions={[
                    can.update && { id: 'edit', label: 'Edit Zone', icon: 'fa-pen', onClick: () => setEditing(true), variant: 'primary' },
                    can.update && { id: 'milestone', label: 'Add Milestone', icon: 'fa-flag', href: route('timeline.create', { zone: zone.id }) },
                    { id: 'project', label: 'Open Project', icon: 'fa-folder', href: route('projects.show', zone.project.id) },
                    can.update && { id: 'delete', label: 'Delete Zone', icon: 'fa-trash', variant: 'danger', onClick: () => remove.run() },
                ].filter(Boolean)}
            >
                <div className="space-y-8">
                    <ProgressBar counts={counts} label={zone.name} />

                    {plan && (
                        <Section title="On the plan" icon="fa-map" href={route('floor-plans.show', plan.id)} linkLabel="Open plan">
                            <PlanMap plan={plan} zones={planZones} highlightZoneId={zone.id} className="max-w-xl" />
                        </Section>
                    )}

                    {pins.length > 0 && (
                        <Section title="Open on the plan" icon="fa-map-pin" href={route('floor-plans.show', pins[0].floor_plan_id)} linkLabel="Open plan">
                            <ul className="space-y-2">
                                {pins.map((pin) => (
                                    <li key={pin.id}><PinRow pin={pin} /></li>
                                ))}
                            </ul>
                        </Section>
                    )}

                    <Section title="Milestones" icon="fa-flag" href={route('timeline')} linkLabel="Timeline">
                        {milestones.length === 0 ? (
                            <p className="text-sm text-white/50">No milestones in this zone yet. Pick this zone when adding or editing one.</p>
                        ) : (
                            <ul className="space-y-2">
                                {milestones.map((m) => (
                                    <li key={m.id}>
                                        <Link href={route('timeline.show', m.id)} className="flex items-center gap-3 rounded-xl bg-white/5 p-3 transition hover:bg-white/10">
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-sm font-medium text-white">{m.title}</span>
                                                <span className="text-xs text-white/45">
                                                    {[shortDate(m.start_date), m.end_date && shortDate(m.end_date)].filter(Boolean).join(' – ')}
                                                    {m.checkpoints > 0 && ` · ${m.checkpoints_signed} of ${m.checkpoints} checkpoints signed off`}
                                                    {m.payment_amount > 0 && ` · ${formatCurrency(m.payment_amount, currency)} ${m.payment_released ? 'released' : 'stage payment'}`}
                                                </span>
                                            </span>
                                            {m.status && <StatusBadge status={m.status} />}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>

                    <Section title="Open to-dos" icon="fa-list-check" href={route('tasks.index')} linkLabel="All to-dos">
                        {tasks.length === 0 ? (
                            <p className="text-sm text-white/50">No open to-dos in this zone.</p>
                        ) : (
                            <ul className="space-y-2">
                                {tasks.map((task) => (
                                    <li key={task.id}>
                                        <Link href={route('tasks.index', { task: task.id })} className="flex items-center gap-3 rounded-xl bg-white/5 p-3 transition hover:bg-white/10">
                                            <span className="min-w-0 flex-1 truncate text-sm font-medium text-white">{task.title}</span>
                                            {task.due_on && <span className="shrink-0 text-xs text-white/45">{shortDate(task.due_on)}</span>}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </Section>

                    <Section title="Latest photos" icon="fa-images" href={route('photos')} linkLabel="All photos">
                        {photos.length === 0 ? (
                            <p className="text-sm text-white/50">No photos in this zone yet.</p>
                        ) : (
                            <div className="grid grid-cols-3 gap-3 sm:grid-cols-6">
                                {photos.map((photo) => (
                                    <Link key={photo.id} href={route('photos.show', photo.id)} className="aspect-square overflow-hidden rounded-xl bg-white/5">
                                        {photo.thumb_url && <img loading="lazy" decoding="async" src={photo.thumb_url} alt={photo.title} className="h-full w-full object-cover" />}
                                    </Link>
                                ))}
                            </div>
                        )}
                    </Section>

                    <div className="grid grid-cols-1 gap-8 lg:grid-cols-2">
                        <Section title="Latest expenses" icon="fa-receipt" href={route('expenses')} linkLabel="All expenses">
                            {expenses.length === 0 ? (
                                <p className="text-sm text-white/50">No expenses in this zone yet.</p>
                            ) : (
                                <ul className="space-y-3">
                                    {expenses.map((expense) => (
                                        <li key={expense.id} className="flex items-center justify-between gap-3">
                                            <Link href={route('expenses.show', expense.id)} className="min-w-0">
                                                <span className="block truncate text-sm font-medium text-white hover:underline">{titleCase(expense.title)}</span>
                                                <span className="text-xs text-white/45">{expense.date}</span>
                                            </Link>
                                            <span className="shrink-0 font-mono text-sm text-white">{formatCurrency(expense.amount, expense.currency || currency)}</span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Section>

                        <Section title="Latest documents" icon="fa-file-alt" href={route('documents')} linkLabel="All documents">
                            {documents.length === 0 ? (
                                <p className="text-sm text-white/50">No documents in this zone yet.</p>
                            ) : (
                                <ul className="space-y-2">
                                    {documents.map((doc) => (
                                        <li key={doc.id}>
                                            <Link href={route('documents.show', doc.id)} className="flex items-center gap-3 rounded-xl bg-white/5 p-2.5 transition hover:bg-white/10">
                                                <i aria-hidden="true" className="fas fa-file-lines w-5 text-center text-rose-300" />
                                                <span className="min-w-0 flex-1 truncate text-sm text-white">{doc.title}</span>
                                                {doc.category && <span className="text-xs text-white/40">{doc.category}</span>}
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Section>
                    </div>
                </div>
            </DetailPage>

            {can.update && <ZoneFormModal show={editing} onClose={() => setEditing(false)} zone={zone} currency={currency} />}
        </AuthenticatedLayout>
    );
}
