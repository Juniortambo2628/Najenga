import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { lazy, Suspense, useCallback, useEffect, useMemo, useState } from 'react';
import DetailPage from '@/Components/DetailPage';
import Button from '@/Components/Button';
import { addDays, daysBetween, levelName, progressColour, progressOn, pinShownOn } from '@/Utils/plan3d';
import formatDate, { shortDate, yearOf } from '@/Utils/formatDate';

// three.js is large: it loads with this page only.
const PlanScene = lazy(() => import('@/Components/PlanScene'));

const STEPS = 60;
const hex = (n) => `#${n.toString(16).padStart(6, '0')}`;

/** A zone's line in the side panel: how far it was on the day; its name picks its room on the plan. */
function ZoneProgress({ zone, progress, rooms, selected, onSelect }) {
    const percent = progress === null ? null : Math.round(progress * 100);
    return (
        <div className={`rounded-xl p-3 transition ${selected ? 'bg-white/10' : 'bg-white/5 hover:bg-white/10'}`}>
            <div className="mb-1.5 flex items-baseline justify-between gap-2 text-xs">
                <button type="button" onClick={onSelect} aria-pressed={selected} className="flex min-w-0 items-center gap-2 rounded text-left text-sm font-medium text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60">
                    <span aria-hidden="true" className="inline-block h-3 w-3 shrink-0 rounded-sm" style={{ background: hex(progressColour(progress)) }} />
                    <span className="truncate">{zone.name}</span>
                </button>
                <span className="shrink-0 text-white/50">{percent === null ? 'Nothing to measure' : `${percent}%`}</span>
            </div>
            {percent !== null && (
                <div
                    role="progressbar"
                    aria-label={`${zone.name}: how far it was on the day`}
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={percent}
                    className="h-2 overflow-hidden rounded-full bg-white/10"
                >
                    <div className="h-full rounded-full" style={{ width: `${percent}%`, background: hex(progressColour(progress)) }} />
                </div>
            )}
            {rooms.length > 0 && <p className="mt-1.5 truncate text-xs text-white/45">{rooms.join(', ')}</p>}
        </div>
    );
}

/**
 * The floor plan in 3D, with a slider through the project's dates: each
 * room's walls rise as its zone's checkpoints were signed off (or its
 * milestones completed), and pins appear when they were made. With the
 * project's other plans, all the floors can stand one above the other.
 */
export default function FloorPlanView3d({ plan, floors = [], zones = [], range }) {
    const total = Math.max(1, daysBetween(range.start, range.end));
    const todayStep = Math.min(total, daysBetween(range.start, range.today));
    const [step, setStep] = useState(todayStep);
    const [playing, setPlaying] = useState(false);
    const [selectedKey, setSelectedKey] = useState(null);
    const [stacked, setStacked] = useState(false);
    const shownFloors = useMemo(() => (stacked ? floors : []), [stacked, floors]);
    // Every room shown, by the key the scene picks it with ("planId:key" on another floor).
    const rooms = useMemo(() => [
        ...plan.rooms.map((r) => ({ ...r, pickKey: r.key, floorName: null })),
        ...shownFloors.flatMap((f) => f.rooms.map((r) => ({ ...r, pickKey: `${f.id}:${r.key}`, floorName: (f.level ?? 0) === (plan.level ?? 0) ? f.title : levelName(f.level ?? 0) }))),
    ], [plan.rooms, plan.level, shownFloors]);
    // Floors, not plans: two plans on one level are one floor.
    const floorCount = new Set([plan, ...floors].map((f) => f.level ?? 0)).size;
    const date = addDays(range.start, step);

    // Play: run from where the slider is to the end, in about STEPS moves.
    useEffect(() => {
        if (!playing) return undefined;
        const stride = Math.max(1, Math.round(total / STEPS));
        const timer = setInterval(() => {
            setStep((s) => {
                if (s >= total) {
                    setPlaying(false);
                    return total;
                }
                return Math.min(total, s + stride);
            });
        }, 150);
        return () => clearInterval(timer);
    }, [playing, total]);

    const play = () => {
        if (step >= total) setStep(0);
        setPlaying((p) => !p);
    };

    const zoneRows = useMemo(() => zones.map((zone) => ({
        zone,
        progress: progressOn(zone, date),
        rooms: rooms.filter((r) => r.zone_id === zone.id),
    })).filter((row) => row.rooms.length > 0), [zones, date, rooms]);
    const measured = zoneRows.filter((r) => r.progress !== null);
    const overall = measured.length ? Math.round((measured.reduce((sum, r) => sum + r.progress, 0) / measured.length) * 100) : null;
    const done = measured.filter((r) => r.progress >= 1).length;
    const pinsShown = [plan, ...shownFloors].flatMap((f) => f.pins || []).filter((p) => pinShownOn(p, date)).length;
    const selectedZoneId = rooms.find((r) => r.pickKey === selectedKey)?.zone_id ?? null;
    const pick = useCallback((key) => setSelectedKey(key), []);

    return (
        <AuthenticatedLayout>
            <DetailPage
                title={`${plan.title} in 3D`}
                subtitle={plan.project_name}
                parent={{ label: 'Floor plans', href: route('floor-plans.index') }}
                summary={[
                    { label: 'On', value: shortDate(date), icon: 'fa-calendar-day', hint: step === todayStep ? `Today, ${yearOf(date)}` : yearOf(date) },
                    { label: 'Overall', value: overall === null ? '—' : `${overall}%`, icon: 'fa-chart-simple', hint: stacked ? 'Average of the zones on every floor' : 'Average of the zones on the plan' },
                    { label: 'Zones done', value: `${done}/${zoneRows.length}`, icon: 'fa-border-all' },
                    { label: 'Pins', value: pinsShown, icon: 'fa-map-pin', hint: 'Made by this day' },
                ]}
                main={{ title: 'The plan in 3D', icon: 'fa-cube' }}
                details={{
                    title: 'Zones on the day',
                    icon: 'fa-border-all',
                    subtitle: 'Walls rise as checkpoints are signed off',
                    content: (
                        <div className="space-y-2">
                            {zoneRows.length === 0 && (
                                <p className="text-sm text-white/50">No room on this plan is in a zone yet. Put the rooms in zones on the plan to see them rise.</p>
                            )}
                            {zoneRows.map((row) => (
                                <ZoneProgress
                                    key={row.zone.id}
                                    zone={row.zone}
                                    progress={row.progress}
                                    rooms={row.rooms.map((r) => (r.floorName ? `${r.name} (${r.floorName})` : r.name))}
                                    selected={row.zone.id === selectedZoneId}
                                    onSelect={() => setSelectedKey(row.zone.id === selectedZoneId ? null : row.rooms[0].pickKey)}
                                />
                            ))}
                        </div>
                    ),
                }}
                actions={[
                    { id: 'plan', label: 'Open Plan', icon: 'fa-map', href: route('floor-plans.show', plan.id), variant: 'primary' },
                    { id: 'zones', label: 'Zones', icon: 'fa-border-all', href: route('zones.index') },
                ]}
            >
                <div className="flex h-full min-h-[22rem] flex-col gap-3">
                    {floorCount > 1 && (
                        <div role="group" aria-label="Floors shown" className="flex flex-wrap items-center gap-2">
                            {[{ value: false, label: levelName(plan.level ?? 0), icon: 'fa-square' }, { value: true, label: `All ${floorCount} floors`, icon: 'fa-layer-group' }].map((m) => (
                                <button
                                    key={String(m.value)}
                                    type="button"
                                    onClick={() => { setStacked(m.value); setSelectedKey(null); }}
                                    aria-pressed={stacked === m.value}
                                    className={`flex items-center gap-2 rounded-xl px-3 py-1.5 text-sm transition ${stacked === m.value ? 'bg-white/10 text-white' : 'text-gray-400 hover:bg-white/5 hover:text-gray-200'}`}
                                >
                                    <i aria-hidden="true" className={`fas ${m.icon} text-xs`} />{m.label}
                                </button>
                            ))}
                        </div>
                    )}
                    <div className="relative min-h-[16rem] flex-1">
                        <Suspense fallback={<p className="py-20 text-center text-gray-400">Loading the 3D view…</p>}>
                            {/* What the picture shows is in the side panel, for each zone. */}
                            <div role="img" aria-label={`${stacked ? `All ${floorCount} floors` : 'The plan'} in 3D on ${formatDate(date)}. Each zone's progress is listed beside it.`} className="absolute inset-0">
                                <PlanScene plan={plan} floors={shownFloors} zones={zones} date={date} selectedKey={selectedKey} onPick={pick} />
                            </div>
                        </Suspense>
                        <p aria-hidden="true" className="pointer-events-none absolute bottom-2 left-3 text-[11px] text-white/50">Drag to turn, scroll or pinch to zoom, click a room to pick it</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-3">
                        <Button type="button" onClick={play} aria-pressed={playing}>
                            <i aria-hidden="true" className={`fas ${playing ? 'fa-pause' : 'fa-play'} mr-2`} />{playing ? 'Pause' : 'Play'}
                        </Button>
                        <label htmlFor="plan-3d-date" className="sr-only">Date</label>
                        <span aria-hidden="true" className="w-24 shrink-0 text-sm text-white/70">{formatDate(date)}</span>
                        <input
                            id="plan-3d-date"
                            type="range"
                            min={0}
                            max={total}
                            value={step}
                            onChange={(e) => {
                                setPlaying(false);
                                setStep(Number(e.target.value));
                            }}
                            aria-valuetext={formatDate(date)}
                            className="min-w-[10rem] flex-1 accent-[#DC143C]"
                        />
                        <Button type="button" variant="secondary" onClick={() => { setPlaying(false); setStep(todayStep); }} disabled={step === todayStep}>
                            Today
                        </Button>
                    </div>
                </div>
            </DetailPage>
        </AuthenticatedLayout>
    );
}
