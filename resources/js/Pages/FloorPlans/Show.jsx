import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import DetailPage from '@/Components/DetailPage';
import { centroid, roomTone, PlanLegend } from '@/Components/PlanMap';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';
import SelectInput from '@/Components/SelectInput';
import useAction, { visit } from '@/Hooks/useAction';
import useUnsavedChangesGuard from '@/Hooks/useUnsavedChangesGuard';

const clamp = (v) => Math.min(1, Math.max(0, v));
const round = (v) => Math.round(v * 10000) / 10000;
const STEP = 0.005;

let nextKey = 0;
/** A new room: a square in the middle of the plan, to drag into place. */
export function newRoom(count) {
    nextKey += 1;
    const s = 0.1;
    return { key: `new-${Date.now()}-${nextKey}`, name: `Room ${count + 1}`, zone_id: null, area_m2: null, outline: [[0.5 - s, 0.5 - s], [0.5 + s, 0.5 - s], [0.5 + s, 0.5 + s], [0.5 - s, 0.5 + s]] };
}

/** An outline moved by dx, dy, kept inside the plan. */
export function moveOutline(outline, dx, dy) {
    const xs = outline.map(([x]) => x);
    const ys = outline.map(([, y]) => y);
    const mx = Math.min(Math.max(dx, -Math.min(...xs)), 1 - Math.max(...xs));
    const my = Math.min(Math.max(dy, -Math.min(...ys)), 1 - Math.max(...ys));
    return outline.map(([x, y]) => [round(x + mx), round(y + my)]);
}

/** The plan with its rooms: click a room to pick it, drag its corners or the room itself. */
function Editor({ plan, rooms, zonesById, selected, onSelect, onChange, editable }) {
    const box = useRef(null);
    const drag = useRef(null);
    const ratio = plan.width && plan.height ? `${plan.width} / ${plan.height}` : undefined;

    const pointAt = (e) => {
        const r = box.current.getBoundingClientRect();
        return [clamp((e.clientX - r.left) / r.width), clamp((e.clientY - r.top) / r.height)];
    };
    const start = (e, room, index) => {
        if (!editable) return;
        e.preventDefault();
        e.stopPropagation();
        e.currentTarget.setPointerCapture?.(e.pointerId);
        onSelect(room.key);
        drag.current = { key: room.key, index, from: pointAt(e), outline: room.outline };
    };
    const move = (e) => {
        const d = drag.current;
        if (!d) return;
        const [x, y] = pointAt(e);
        const outline = d.index === null
            ? moveOutline(d.outline, x - d.from[0], y - d.from[1])
            : d.outline.map((p, i) => (i === d.index ? [round(x), round(y)] : p));
        onChange(d.key, { outline });
    };
    const end = () => {
        drag.current = null;
    };
    const nudge = (e, room, index) => {
        const keys = { ArrowLeft: [-STEP, 0], ArrowRight: [STEP, 0], ArrowUp: [0, -STEP], ArrowDown: [0, STEP] };
        const delta = keys[e.key];
        if (!delta) return;
        e.preventDefault();
        onChange(room.key, { outline: room.outline.map((p, i) => (i === index ? [round(clamp(p[0] + delta[0])), round(clamp(p[1] + delta[1]))] : p)) });
    };

    return (
        <div ref={box} onPointerMove={move} onPointerUp={end} onPointerCancel={end} className="relative w-full touch-none select-none overflow-hidden rounded-xl bg-white" style={{ aspectRatio: ratio }}>
            {plan.image_url && <img src={plan.image_url} alt={`Floor plan: ${plan.title}`} draggable={false} className="block h-full w-full object-contain" />}
            <svg viewBox="0 0 1 1" preserveAspectRatio="none" className="absolute inset-0 h-full w-full" aria-hidden="true">
                {rooms.map((room) => {
                    const tone = roomTone(zonesById[room.zone_id]);
                    const isSelected = room.key === selected;
                    return (
                        <polygon
                            key={room.key}
                            points={room.outline.map(([x, y]) => `${x},${y}`).join(' ')}
                            fill={tone.fill}
                            stroke={isSelected ? '#DC143C' : tone.stroke}
                            strokeWidth={isSelected ? 3 : 1.5}
                            vectorEffect="non-scaling-stroke"
                            className={editable ? 'cursor-move' : 'cursor-pointer'}
                            onPointerDown={(e) => (editable ? start(e, room, null) : onSelect(room.key))}
                        />
                    );
                })}
            </svg>
            {rooms.map((room) => {
                const [cx, cy] = centroid(room.outline);
                return (
                    <span key={`label-${room.key}`} style={{ left: `${cx * 100}%`, top: `${cy * 100}%` }} className="pointer-events-none absolute -translate-x-1/2 -translate-y-1/2 max-w-[9rem] truncate rounded-md bg-black/70 px-1.5 py-0.5 text-[11px] font-semibold text-white">
                        {room.name}
                    </span>
                );
            })}
            {editable && rooms.filter((r) => r.key === selected).flatMap((room) => room.outline.map(([x, y], i) => (
                <button
                    key={`${room.key}-${i}`}
                    type="button"
                    aria-label={`${room.name}: corner ${i + 1} (arrow keys move it)`}
                    style={{ left: `${x * 100}%`, top: `${y * 100}%` }}
                    onPointerDown={(e) => start(e, room, i)}
                    onKeyDown={(e) => nudge(e, room, i)}
                    className="absolute h-6 w-6 -translate-x-1/2 -translate-y-1/2 cursor-grab rounded-full border-2 border-white bg-[#DC143C] shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60"
                />
            )))}
        </div>
    );
}

/** One room in the side panel: its name, zone and area, and remove. */
function RoomFields({ room, zones, onChange, onRemove, editable, errors = {} }) {
    const id = `room-${room.key}`;
    return (
        <div className="space-y-3 rounded-xl border border-[#DC143C]/40 bg-white/5 p-3">
            <div>
                <InputLabel htmlFor={`${id}-name`} value="Name" />
                <TextInput id={`${id}-name`} value={room.name} disabled={!editable} onChange={(e) => onChange({ name: e.target.value })} aria-invalid={!!errors.name} aria-describedby={errors.name ? `${id}-name-error` : undefined} className="mt-1 block w-full" />
                <InputError id={`${id}-name-error`} message={errors.name} className="mt-1" />
            </div>
            <div>
                <InputLabel htmlFor={`${id}-zone`} value="Zone" />
                <SelectInput id={`${id}-zone`} value={room.zone_id ?? ''} disabled={!editable} onChange={(e) => onChange({ zone_id: e.target.value ? Number(e.target.value) : null })} aria-invalid={!!errors.zone_id} aria-describedby={errors.zone_id ? `${id}-zone-error` : undefined} placeholder="No zone yet" className="mt-1 block w-full">
                    {zones.map((z) => <option key={z.id} value={z.id}>{z.name}</option>)}
                </SelectInput>
                <InputError id={`${id}-zone-error`} message={errors.zone_id} className="mt-1" />
            </div>
            <div>
                <InputLabel htmlFor={`${id}-area`} value="Area (m²)" />
                <TextInput id={`${id}-area`} type="number" min="0" step="0.1" value={room.area_m2 ?? ''} disabled={!editable} onChange={(e) => onChange({ area_m2: e.target.value === '' ? null : Number(e.target.value) })} aria-invalid={!!errors.area_m2} aria-describedby={errors.area_m2 ? `${id}-area-error` : undefined} placeholder="Optional" className="mt-1 block w-full" />
                <InputError id={`${id}-area-error`} message={errors.area_m2} className="mt-1" />
            </div>
            {editable && (
                <button type="button" onClick={onRemove} className="text-sm text-gray-400 hover:text-red-400">
                    <i aria-hidden="true" className="fas fa-trash mr-1.5" />Remove room
                </button>
            )}
        </div>
    );
}

/**
 * A floor plan and its rooms: read from the plan (by Claude), or drawn by hand;
 * each room is put in one of the project's zones (or gets one on save), and
 * coloured by how far that zone is.
 */
export default function FloorPlanShow({ plan, zones = [], can = {} }) {
    const [rooms, setRooms] = useState(plan.rooms);
    const [selected, setSelected] = useState(null);
    const [dirty, setDirty] = useState(false);
    const [makeZones, setMakeZones] = useState(true);
    // Server errors per room, by its place in the list ("rooms.2.name").
    const [roomErrors, setRoomErrors] = useState({});
    const zonesById = Object.fromEntries(zones.map((z) => [z.id, z]));
    const reading = plan.read_status === 'reading';
    useUnsavedChangesGuard(dirty);

    // What Claude read (or another person saved) replaces the rooms while nothing is being edited here.
    useEffect(() => {
        if (!dirty) setRooms(plan.rooms);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- follow the server's rooms only
    }, [plan.rooms]);

    // While Claude reads, look again every few seconds.
    useEffect(() => {
        if (!reading) return undefined;
        const timer = setInterval(() => router.reload({ only: ['plan', 'zones'] }), 4000);
        return () => clearInterval(timer);
    }, [reading]);

    const change = (key, patch) => {
        setRooms((list) => list.map((r) => (r.key === key ? { ...r, ...patch } : r)));
        setDirty(true);
    };
    const add = () => {
        const room = newRoom(rooms.length);
        setRooms((list) => [...list, room]);
        setSelected(room.key);
        setDirty(true);
    };
    const remove = (key) => {
        setRooms((list) => list.filter((r) => r.key !== key));
        setSelected(null);
        setDirty(true);
    };

    const save = useAction(
        () => visit('patch', route('floor-plans.update', plan.id), {
            rooms: rooms.map(({ key, name, zone_id, area_m2, outline }) => ({ key: key.startsWith('new-') ? null : key, name, zone_id, area_m2, outline })),
            create_zones: makeZones,
        }),
        {
            key: () => 'save',
            onError: (err) => {
                const byRoom = {};
                Object.entries(err?.errors || {}).forEach(([field, message]) => {
                    const match = field.match(/^rooms\.(\d+)\.(name|zone_id|area_m2)/);
                    if (match) (byRoom[rooms[match[1]]?.key] ??= {})[match[2]] = message;
                });
                setRoomErrors(byRoom);
                const first = Object.keys(byRoom)[0];
                if (first) setSelected(first);
            },
            onSuccess: (page) => {
                setRoomErrors({});
                setDirty(false);
                setSelected(null);
                if (page?.props?.plan) setRooms(page.props.plan.rooms);
            },
        },
    );
    const read = useAction(() => visit('post', route('floor-plans.read', plan.id)), {
        confirm: rooms.length ? { title: 'Read the rooms again?', message: 'The rooms read from the plan replace the rooms marked now.', confirmLabel: 'Read rooms' } : undefined,
        key: () => 'read',
        onSuccess: () => setDirty(false),
    });
    const destroy = useAction(() => visit('delete', route('floor-plans.destroy', plan.id)), {
        confirm: { title: `Delete "${plan.title}"?`, message: 'The plan and its rooms go; the zones and everything in them stay.', confirmLabel: 'Delete plan' },
        key: () => 'delete',
        onSuccess: () => setDirty(false),
    });

    const current = rooms.find((r) => r.key === selected);
    const linked = rooms.filter((r) => r.zone_id).length;

    return (
        <AuthenticatedLayout>
            <DetailPage
                title={plan.title}
                subtitle={plan.project_name}
                parent={{ label: 'Floor plans', href: route('floor-plans.index') }}
                summary={[
                    { label: 'Rooms', value: rooms.length, icon: 'fa-vector-square' },
                    { label: 'In a zone', value: `${linked}/${rooms.length}`, icon: 'fa-border-all' },
                ]}
                main={{ title: 'Plan', icon: 'fa-map' }}
                details={{
                    title: 'Rooms',
                    icon: 'fa-vector-square',
                    subtitle: can.update ? 'Pick a room on the plan or here' : undefined,
                    content: (
                        <div className="space-y-3">
                            {rooms.length === 0 && (
                                <p className="text-sm text-white/50">
                                    No rooms yet. {can.update && (can.read ? 'Read them from the plan, or add them by hand.' : 'Add them by hand: Add Room, then drag its corners onto the walls.')}
                                </p>
                            )}
                            <ul className="space-y-1.5">
                                {rooms.map((room) => (
                                    <li key={room.key}>
                                        {room.key === selected ? (
                                            <RoomFields room={room} zones={zones} errors={roomErrors[room.key]} editable={can.update} onChange={(patch) => change(room.key, patch)} onRemove={() => remove(room.key)} />
                                        ) : (
                                            <button type="button" onClick={() => setSelected(room.key)} className="flex w-full items-center gap-2 rounded-xl px-3 py-2 text-left text-sm text-gray-300 transition hover:bg-white/5 hover:text-white">
                                                <span aria-hidden="true" className="inline-block h-3 w-3 shrink-0 rounded-sm border" style={{ background: roomTone(zonesById[room.zone_id]).fill, borderColor: roomTone(zonesById[room.zone_id]).stroke }} />
                                                <span className="min-w-0 flex-1 truncate">{room.name}</span>
                                                <span className="shrink-0 text-xs text-white/40">{zonesById[room.zone_id]?.name ?? 'No zone'}</span>
                                            </button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                            {can.update && rooms.some((r) => !r.zone_id) && (
                                <label className="flex items-start gap-2 pt-2 text-sm text-gray-300">
                                    <input type="checkbox" checked={makeZones} onChange={(e) => setMakeZones(e.target.checked)} className="mt-0.5 rounded border-gray-400 bg-white/5 text-[#DC143C] focus:ring-[#DC143C]" />
                                    On save, make a zone for each room without one
                                </label>
                            )}
                        </div>
                    ),
                }}
                actions={[
                    can.update && { id: 'save', label: save.pending ? 'Saving...' : 'Save', icon: 'fa-floppy-disk', onClick: () => save.run(), variant: 'primary', disabled: !dirty || save.pending },
                    can.update && { id: 'add', label: 'Add Room', icon: 'fa-plus', onClick: add },
                    can.update && can.read && { id: 'read', label: reading || read.pending ? 'Reading...' : 'Read Rooms', icon: 'fa-wand-magic-sparkles', onClick: () => read.run(), disabled: reading || read.pending },
                    { id: 'zones', label: 'Zones', icon: 'fa-border-all', href: route('zones.index') },
                    can.update && { id: 'delete', label: 'Delete Plan', icon: 'fa-trash', variant: 'danger', onClick: () => destroy.run() },
                ].filter(Boolean)}
            >
                <div className="space-y-3">
                    {reading && (
                        <p role="status" className="rounded-xl border border-white/10 bg-white/5 p-3 text-sm text-white/70">
                            <i aria-hidden="true" className="fas fa-spinner fa-spin mr-2" />Reading the rooms from the plan. They appear here when it's done, usually within a minute.
                        </p>
                    )}
                    {plan.read_status === 'failed' && plan.read_error && (
                        <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-200">{plan.read_error}</p>
                    )}
                    {plan.read_status === 'read' && !dirty && rooms.length > 0 && can.update && (
                        <p className="text-xs text-white/50">The outlines read from the plan are a first draft: pick a room to check its corners, name and zone, then Save.</p>
                    )}
                    <Editor plan={plan} rooms={rooms} zonesById={zonesById} selected={selected} onSelect={setSelected} onChange={change} editable={can.update} />
                    <PlanLegend />
                </div>
            </DetailPage>
        </AuthenticatedLayout>
    );
}
