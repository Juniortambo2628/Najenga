import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import DashboardPage from '@/Components/DashboardPage';
import SummaryCards from '@/Components/SummaryCards';
import EmptyState from '@/Components/EmptyState';
import ZoneCard from '@/Components/ZoneCard';
import ZoneFormModal from '@/Components/ZoneFormModal';
import PlanMap, { PlanLegend } from '@/Components/PlanMap';
import useActiveProjectId from '@/Hooks/useActiveProjectId';
import useRole from '@/Hooks/useRole';
import { editableProjects } from '@/Hooks/useVisibleActions';
import { rootBreadcrumbs } from '@/Config/navigation';
import { formatCurrency, formatCurrencyCompact } from '@/Config/currencies';

/** The totals the summary cards show, over some zones. */
export function zoneTotals(zones) {
    return zones.reduce(
        (t, z) => ({
            spent: t.spent + (z.spent || 0),
            budget: t.budget + (z.budget || 0),
            milestones: t.milestones + z.counts.milestones,
            milestonesDone: t.milestonesDone + z.counts.milestones_done,
            checkpoints: t.checkpoints + z.counts.checkpoints,
            checkpointsSigned: t.checkpointsSigned + z.counts.checkpoints_signed,
        }),
        { spent: 0, budget: 0, milestones: 0, milestonesDone: 0, checkpoints: 0, checkpointsSigned: 0 },
    );
}

function ZoneGrid({ zones, currency }) {
    return (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 2xl:grid-cols-3">
            {zones.map((zone) => (
                <ZoneCard key={zone.id} zone={zone} currency={currency} />
            ))}
        </div>
    );
}

/** The project's floor plans with each room coloured by its zone's progress; tabs when there are several. */
function PlanSection({ plans, zones }) {
    const [index, setIndex] = useState(0);
    const plan = plans[Math.min(index, plans.length - 1)];
    return (
        <section className="panel mb-6 space-y-4 p-5">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <h2 className="flex items-center gap-2 text-lg font-bold text-white">
                    <i aria-hidden="true" className="fas fa-map text-sm text-rose-300" />
                    Progress on the plan
                </h2>
                <div className="flex flex-wrap items-center gap-2">
                    {plans.length > 1 && plans.map((p, i) => (
                        <button
                            key={p.id}
                            type="button"
                            onClick={() => setIndex(i)}
                            aria-pressed={p.id === plan.id}
                            className={`rounded-xl px-3 py-1.5 text-sm transition ${p.id === plan.id ? 'bg-white/10 text-white' : 'text-gray-400 hover:bg-white/5 hover:text-gray-200'}`}
                        >
                            {p.title}
                        </button>
                    ))}
                    <Link href={route('floor-plans.3d', plan.id)} className="text-sm text-[#DC143C] hover:text-white">3D view</Link>
                    <Link href={route('floor-plans.show', plan.id)} className="text-sm text-[#DC143C] hover:text-white">Open plan</Link>
                </div>
            </div>
            <PlanMap plan={plan} zones={zones} />
            <PlanLegend />
        </section>
    );
}

/**
 * Zones: a project's parts (Kitchen, Living room, Garden), each with its
 * spending, milestones and checkpoints. The project picked in the switcher,
 * or every project's zones, project by project.
 */
export default function ZonesIndex({ zones = [], projects = [], plans = [] }) {
    const [activeId] = useActiveProjectId();
    const [adding, setAdding] = useState(false);
    const project = projects.find((p) => String(p.id) === String(activeId)) ?? null;
    const { canEdit } = useRole(project?.id);
    const writable = editableProjects(projects);
    const canAdd = project ? canEdit : writable.length > 0;

    const shown = useMemo(() => (project ? zones.filter((z) => z.project_id === project.id) : zones), [zones, project]);
    const groups = useMemo(
        () => projects.map((p) => ({ project: p, zones: zones.filter((z) => z.project_id === p.id) })).filter((g) => g.zones.length > 0),
        [projects, zones],
    );

    const shownPlans = useMemo(() => (project ? plans.filter((p) => p.project_id === project.id) : plans).filter((p) => p.rooms.length > 0), [plans, project]);
    const totals = zoneTotals(shown);
    const currency = project?.currency;
    const cards = [
        { label: 'Zones', value: shown.length, icon: 'fa-border-all' },
        currency
            ? {
                  label: 'Spent in zones',
                  value: formatCurrencyCompact(totals.spent, currency),
                  icon: 'fa-wallet',
                  hint: totals.budget ? `of ${formatCurrency(totals.budget, currency)} budgeted` : formatCurrency(totals.spent, currency),
              }
            : { label: 'Projects with zones', value: groups.length, icon: 'fa-diagram-project' },
        { label: 'Milestones done', value: `${totals.milestonesDone}/${totals.milestones}`, icon: 'fa-flag' },
        { label: 'Checkpoints signed off', value: `${totals.checkpointsSigned}/${totals.checkpoints}`, icon: 'fa-clipboard-check' },
    ];

    return (
        <AuthenticatedLayout>
            <Head title={project ? `${project.name} · Zones` : 'Zones'} />

            <DashboardPage
                hero={{
                    title: 'Zones',
                    subtitle: project
                        ? `The parts of ${project.name}: each one's spending, milestones and checkpoints`
                        : 'The parts of your projects: each one\'s spending, milestones and checkpoints',
                    breadcrumbs: [...rootBreadcrumbs(), { label: 'Zones' }],
                }}
                summary={<SummaryCards cards={cards} stackOnPhones />}
                toolbar={{
                    actions: [
                        ...(canAdd ? [{ id: 'add', label: 'Add Zone', icon: 'fa-plus', onClick: () => setAdding(true), variant: 'primary' }] : []),
                        { id: 'plans', label: 'Floor Plans', icon: 'fa-map', href: route('floor-plans.index') },
                    ],
                }}
            >
                {shownPlans.length > 0 && <PlanSection key={project?.id ?? 'all'} plans={shownPlans} zones={zones} />}
                {shown.length === 0 ? (
                    <EmptyState
                        icon="fa-border-all"
                        title="No zones yet"
                        message="Split the project into its parts (Kitchen, Living room, Garden) to follow each one's spending, milestones and checkpoints."
                        action={canAdd ? { label: 'Add Zone', onClick: () => setAdding(true) } : undefined}
                    />
                ) : project ? (
                    <ZoneGrid zones={shown} currency={currency} />
                ) : (
                    <div className="space-y-8">
                        {groups.map(({ project: p, zones: own }) => (
                            <section key={p.id}>
                                <h2 className="mb-4 flex items-center gap-2 text-lg font-bold text-white">
                                    <i aria-hidden="true" className="fas fa-diagram-project text-sm text-rose-300" />
                                    {p.name}
                                </h2>
                                <ZoneGrid zones={own} currency={p.currency} />
                            </section>
                        ))}
                    </div>
                )}
            </DashboardPage>

            <ZoneFormModal
                show={adding}
                onClose={() => setAdding(false)}
                projectId={project?.id ?? null}
                projects={writable}
                currency={currency}
            />
        </AuthenticatedLayout>
    );
}
