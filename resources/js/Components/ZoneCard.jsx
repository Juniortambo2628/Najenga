import { Link } from '@inertiajs/react';
import BudgetBar from '@/Components/BudgetBar';

/** Checkpoints signed off as a share of all of them (null when there are none). */
export function checkpointProgress({ checkpoints = 0, checkpoints_signed = 0 } = {}) {
    if (!checkpoints) return null;
    return Math.round((checkpoints_signed / checkpoints) * 100);
}

/** "3 of 5 checkpoints signed off", or what there is when there are none. */
export function progressLabel(counts = {}) {
    if (counts.checkpoints) return `${counts.checkpoints_signed} of ${counts.checkpoints} checkpoints signed off`;
    if (counts.milestones) return `${counts.milestones_done} of ${counts.milestones} milestones done`;
    return 'No milestones yet';
}

/** How far a zone (or a milestone) is: its checkpoints signed off, as a bar. */
export function ProgressBar({ counts, label }) {
    const percent = checkpointProgress(counts) ?? 0;
    return (
        <div>
            <div className="mb-1.5 flex items-baseline justify-between gap-2 text-xs">
                <span className="text-white/60">{progressLabel(counts)}</span>
                {counts.checkpoints > 0 && <span className="text-white/50">{percent}%</span>}
            </div>
            <div
                role="progressbar"
                aria-label={`Checkpoints signed off for ${label}`}
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={percent}
                className="h-2 overflow-hidden rounded-full bg-white/10"
            >
                <div className="h-full rounded-full bg-emerald-500" style={{ width: `${percent}%` }} />
            </div>
        </div>
    );
}

/**
 * One zone on the Zones page: its spending against its budget, how far its
 * checkpoints are, and what's in it. Opens the zone's page.
 */
export default function ZoneCard({ zone, currency }) {
    const { counts } = zone;
    return (
        <Link
            href={route('zones.show', zone.id)}
            className="panel group flex flex-col gap-4 p-5 transition hover:border-rose-300/30 focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60"
        >
            <div className="min-w-0">
                <h3 className="truncate text-lg font-semibold text-white group-hover:text-rose-100">{zone.name}</h3>
                {zone.description && <p className="mt-0.5 line-clamp-2 text-sm text-white/50">{zone.description}</p>}
            </div>
            <BudgetBar spent={zone.spent} budget={zone.budget} currency={currency} label={zone.name} />
            <ProgressBar counts={counts} label={zone.name} />
            <div className="mt-auto flex gap-3 text-xs text-white/50">
                <span title="Milestones done"><i aria-hidden="true" className="fas fa-flag mr-1" />{counts.milestones_done}/{counts.milestones}</span>
                <span title="Open to-dos"><i aria-hidden="true" className="fas fa-list-check mr-1" />{counts.open_tasks ?? 0}</span>
                <span title="Expenses"><i aria-hidden="true" className="fas fa-receipt mr-1" />{counts.expenses}</span>
                <span title="Photos"><i aria-hidden="true" className="fas fa-images mr-1" />{counts.photos}</span>
                <span title="Documents"><i aria-hidden="true" className="fas fa-file-alt mr-1" />{counts.documents}</span>
            </div>
        </Link>
    );
}
