import { Link } from '@inertiajs/react';
import { checkpointProgress, progressLabel } from '@/Components/ZoneCard';
import { PinMarker } from '@/Components/PlanPins';

/** The middle of a room's outline, as fractions of the plan, for its label. */
export function centroid(outline = []) {
    if (!outline.length) return [0.5, 0.5];
    const sum = outline.reduce(([sx, sy], [x, y]) => [sx + x, sy + y], [0, 0]);
    return [sum[0] / outline.length, sum[1] / outline.length];
}

/** How a room is coloured: by its zone's checkpoints signed off. */
export function roomTone(zone) {
    if (!zone) return { key: 'none', fill: 'rgba(148,163,184,0.18)', stroke: 'rgba(148,163,184,0.7)', label: 'Not in a zone' };
    const percent = checkpointProgress(zone.counts);
    if (percent === null) return { key: 'unchecked', fill: 'rgba(96,165,250,0.22)', stroke: 'rgba(96,165,250,0.9)', label: 'No checkpoints yet' };
    if (percent >= 100) return { key: 'done', fill: 'rgba(16,185,129,0.35)', stroke: 'rgba(16,185,129,1)', label: 'All signed off' };
    if (percent > 0) return { key: 'partial', fill: 'rgba(245,158,11,0.32)', stroke: 'rgba(245,158,11,1)', label: 'Partly signed off' };
    return { key: 'started', fill: 'rgba(225,29,72,0.28)', stroke: 'rgba(225,29,72,1)', label: 'Nothing signed off yet' };
}

const LEGEND = ['done', 'partial', 'started', 'unchecked', 'none'];

export function PlanLegend() {
    const tones = { done: roomTone({ counts: { checkpoints: 1, checkpoints_signed: 1 } }), partial: roomTone({ counts: { checkpoints: 2, checkpoints_signed: 1 } }), started: roomTone({ counts: { checkpoints: 1, checkpoints_signed: 0 } }), unchecked: roomTone({ counts: {} }), none: roomTone(null) };
    return (
        <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-white/60">
            {LEGEND.map((key) => (
                <li key={key} className="flex items-center gap-1.5">
                    <span aria-hidden="true" className="inline-block h-3 w-3 rounded-sm border" style={{ background: tones[key].fill, borderColor: tones[key].stroke }} />
                    {tones[key].label}
                </li>
            ))}
        </ul>
    );
}

/**
 * A floor plan with its rooms drawn on it, each coloured by how far its
 * zone's checkpoints are, and opening the zone's page. `highlightZoneId`
 * picks one zone out (a zone's own page).
 */
export default function PlanMap({ plan, zones = [], highlightZoneId = null, showPins = true, className = '' }) {
    const byId = Object.fromEntries(zones.map((z) => [z.id, z]));
    const ratio = plan.width && plan.height ? `${plan.width} / ${plan.height}` : undefined;

    return (
        <div className={`relative w-full overflow-hidden rounded-xl bg-white ${className}`} style={{ aspectRatio: ratio }}>
            {plan.image_url && <img src={plan.image_url} alt={`Floor plan: ${plan.title}`} className="block h-full w-full object-contain" />}
            <svg viewBox="0 0 1 1" preserveAspectRatio="none" className="absolute inset-0 h-full w-full" aria-hidden="true">
                {plan.rooms.map((room) => {
                    const zone = byId[room.zone_id];
                    const tone = roomTone(zone);
                    const dim = highlightZoneId && room.zone_id !== highlightZoneId;
                    return (
                        <polygon
                            key={room.key}
                            points={room.outline.map(([x, y]) => `${x},${y}`).join(' ')}
                            fill={tone.fill}
                            stroke={tone.stroke}
                            strokeWidth={highlightZoneId && !dim ? 3 : 1.5}
                            vectorEffect="non-scaling-stroke"
                            opacity={dim ? 0.35 : 1}
                        />
                    );
                })}
            </svg>
            {plan.rooms.map((room) => {
                const zone = byId[room.zone_id];
                const [cx, cy] = centroid(room.outline);
                const label = (
                    <>
                        <span className="block font-semibold">{room.name}</span>
                        {zone && <span className="block text-[10px] font-normal opacity-80">{progressLabel(zone.counts)}</span>}
                    </>
                );
                const style = { left: `${cx * 100}%`, top: `${cy * 100}%` };
                const classes = 'absolute -translate-x-1/2 -translate-y-1/2 max-w-[9rem] rounded-md bg-black/70 px-1.5 py-0.5 text-center text-[11px] leading-tight text-white';
                return zone ? (
                    <Link key={room.key} href={route('zones.show', zone.id)} style={style} className={`${classes} hover:bg-black/90 focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60`}>
                        {label}
                    </Link>
                ) : (
                    <span key={room.key} style={style} className={classes}>{label}</span>
                );
            })}
            {showPins && (plan.pins ?? [])
                .filter((pin) => !pin.resolved && (!highlightZoneId || pin.zone_id === highlightZoneId))
                .map((pin) => <PinMarker key={`pin-${pin.id}`} pin={pin} />)}
        </div>
    );
}
