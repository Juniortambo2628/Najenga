import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Link, router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import DetailPage from '@/Components/DetailPage';
import { centroid, roomTone, PlanLegend } from '@/Components/PlanMap';
import { PinMarker, PinRow, pinMeta } from '@/Components/PlanPins';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import TextArea from '@/Components/TextArea';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';
import SelectInput from '@/Components/SelectInput';
import useAction, { visit } from '@/Hooks/useAction';
import useUnsavedChangesGuard from '@/Hooks/useUnsavedChangesGuard';
import { LEVELS, levelName, OPENING_WIDTH_M, planRatio } from '@/Utils/plan3d';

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

/** Whether a point (0 to 1 across the plan) is inside an outline. */
export function insideOutline([x, y], outline = []) {
    let inside = false;
    for (let i = 0, j = outline.length - 1; i < outline.length; j = i, i += 1) {
        const [xi, yi] = outline[i];
        const [xj, yj] = outline[j];
        if ((yi > y) !== (yj > y) && x < ((xj - xi) * (y - yi)) / (yj - yi) + xi) inside = !inside;
    }
    return inside;
}

/**
 * The nearest wall of any room to a point, if one is within `near` (in
 * plan-width units, with y scaled by the plan's ratio so a step is the same
 * length both ways): { room, at } with `at` the point on that wall.
 */
export function nearestWall([x, y], rooms = [], ratio = 1, near = 0.03) {
    let best = null;
    rooms.forEach((room) => room.outline.forEach(([x1, y1], i) => {
        const [x2, y2] = room.outline[(i + 1) % room.outline.length];
        const dx = x2 - x1;
        const dy = (y2 - y1) * ratio;
        const len2 = dx * dx + dy * dy;
        if (!len2) return;
        const t = Math.max(0, Math.min(1, ((x - x1) * dx + (y - y1) * ratio * dy) / len2));
        const px = x1 + t * dx;
        const py = y1 + (t * dy) / ratio;
        const dist = Math.hypot(x - px, (y - py) * ratio);
        if (dist <= near && (!best || dist < best.dist)) best = { dist, room, at: [round(px), round(py)] };
    }));
    return best;
}

/** A door or window put where it was clicked: onto the nearest wall when one is that close. */
export const snapToWall = (point, rooms, ratio, near) => nearestWall(point, rooms, ratio, near)?.at ?? [round(point[0]), round(point[1])];

/** "Door 2", "Window 1": numbered among the openings of its kind. */
export function openingName(opening, openings = []) {
    const kind = OPENING_KINDS.find((k) => k.value === opening.kind) ?? OPENING_KINDS[0];
    return `${kind.label} ${openings.filter((o) => o.kind === opening.kind).indexOf(opening) + 1}`;
}

const OPENING_KINDS = [
    { value: 'door', label: 'Door', icon: 'fa-door-open' },
    { value: 'window', label: 'Window', icon: 'fa-window-maximize' },
];

/** The plan with its rooms: click a room to pick it, drag its corners or the room itself. */
function Editor({ plan, rooms, zonesById, selected, onSelect, onChange, editable, mode = 'rooms', pins = [], selectedPin = null, onSelectPin, onPlace, openings = [], selectedOpening = null, onSelectOpening, onMoveOpening, onRemoveOpening }) {
    // Pins and doors or windows are placed with a click; rooms are dragged.
    const pinning = mode === 'pins' || mode === 'openings';
    const box = useRef(null);
    const drag = useRef(null);
    // Pinning without a mouse: the plan takes focus, the arrow keys move a
    // marker (Shift for bigger steps) and Enter pins there.
    const [aim, setAim] = useState(null);
    const ratio = plan.width && plan.height ? `${plan.width} / ${plan.height}` : undefined;

    const pointAt = (e) => {
        const r = box.current.getBoundingClientRect();
        return [clamp((e.clientX - r.left) / r.width), clamp((e.clientY - r.top) / r.height)];
    };
    const start = (e, room, index) => {
        if (!editable || pinning) return;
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

    const keyPinning = pinning && editable;
    const aimKey = (e) => {
        if (e.target !== e.currentTarget) return;
        const step = e.shiftKey ? STEP * 10 : STEP;
        const keys = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] };
        const at = aim ?? [0.5, 0.5];
        if (keys[e.key]) {
            e.preventDefault();
            setAim([round(clamp(at[0] + keys[e.key][0])), round(clamp(at[1] + keys[e.key][1]))]);
        } else if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            onPlace?.(...at);
        }
    };
    const aimRoom = aim && rooms.find((room) => insideOutline(aim, room.outline));

    return (
        <div
            ref={box}
            onPointerMove={move}
            onPointerUp={end}
            onPointerCancel={end}
            onClick={(e) => keyPinning && onPlace?.(...pointAt(e))}
            {...(keyPinning ? {
                tabIndex: 0,
                role: 'application',
                'aria-label': `The plan. Move the marker with the arrow keys (Shift for bigger steps), then press Enter to ${mode === 'openings' ? 'add a door or window' : 'pin'} there.`,
                'aria-describedby': 'plan-aim-status',
                onKeyDown: aimKey,
                onFocus: (e) => e.target === e.currentTarget && setAim((at) => at ?? [0.5, 0.5]),
                onBlur: (e) => e.target === e.currentTarget && setAim(null),
            } : {})}
            className={`relative w-full touch-none select-none overflow-hidden rounded-xl bg-white ${keyPinning ? 'cursor-crosshair focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60' : ''}`}
            style={{ aspectRatio: ratio }}
        >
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
                            className={pinning ? '' : editable ? 'cursor-move' : 'cursor-pointer'}
                            onPointerDown={(e) => (pinning ? null : editable ? start(e, room, null) : onSelect(room.key))}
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
            {mode === 'pins' && pins.map((pin) => <PinMarker key={pin.id} pin={pin} selected={pin.id === selectedPin} onSelect={onSelectPin} />)}
            {mode === 'openings' && openings.map((o) => {
                const kind = OPENING_KINDS.find((k) => k.value === o.kind) ?? OPENING_KINDS[0];
                const isSelected = o.key === selectedOpening;
                const label = `${openingName(o, openings)}${editable ? ' (arrow keys move it, Delete removes it)' : ''}`;
                return (
                    <button
                        key={o.key}
                        type="button"
                        aria-label={label}
                        aria-pressed={isSelected}
                        title={label}
                        style={{ left: `${o.at[0] * 100}%`, top: `${o.at[1] * 100}%` }}
                        onClick={(e) => { e.stopPropagation(); onSelectOpening?.(isSelected ? null : o.key); }}
                        onKeyDown={(e) => {
                            if (!editable) return;
                            const keys = { ArrowLeft: [-STEP, 0], ArrowRight: [STEP, 0], ArrowUp: [0, -STEP], ArrowDown: [0, STEP] };
                            if (keys[e.key]) {
                                e.preventDefault();
                                onMoveOpening?.(o.key, [round(clamp(o.at[0] + keys[e.key][0])), round(clamp(o.at[1] + keys[e.key][1]))]);
                            } else if (e.key === 'Delete' || e.key === 'Backspace') {
                                e.preventDefault();
                                onRemoveOpening?.(o.key);
                                // Back to the plan, aiming where it was.
                                setAim(o.at);
                                box.current?.focus();
                            }
                        }}
                        className={`absolute flex h-6 w-6 -translate-x-1/2 -translate-y-1/2 items-center justify-center rounded-full border-2 text-[10px] text-white shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60 ${o.kind === 'window' ? 'bg-indigo-600' : 'bg-stone-600'} ${isSelected ? 'border-[#DC143C] ring-2 ring-[#DC143C]' : 'border-white'}`}
                    >
                        <i aria-hidden="true" className={`fas ${kind.icon}`} />
                    </button>
                );
            })}
            {keyPinning && aim && (
                <span aria-hidden="true" style={{ left: `${aim[0] * 100}%`, top: `${aim[1] * 100}%` }} className="pointer-events-none absolute -translate-x-1/2 -translate-y-1/2 text-2xl text-[#DC143C] drop-shadow">
                    <i className="fas fa-crosshairs" />
                </span>
            )}
            {keyPinning && (
                <span id="plan-aim-status" aria-live="polite" className="sr-only">
                    {aim ? `Marker ${Math.round(aim[0] * 100)}% across, ${Math.round(aim[1] * 100)}% down${aimRoom ? `, in ${aimRoom.name}` : ', in no room'}.` : ''}
                </span>
            )}
            {editable && !pinning && rooms.filter((r) => r.key === selected).flatMap((room) => room.outline.map(([x, y], i) => (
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
                <div className="flex flex-wrap items-center gap-4">
                    <button
                        type="button"
                        onKeyDown={(e) => {
                            const keys = { ArrowLeft: [-STEP, 0], ArrowRight: [STEP, 0], ArrowUp: [0, -STEP], ArrowDown: [0, STEP] };
                            if (!keys[e.key]) return;
                            e.preventDefault();
                            onChange({ outline: moveOutline(room.outline, ...keys[e.key]) });
                        }}
                        className="text-sm text-gray-400 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60 rounded"
                        aria-label={`Move (arrow keys): ${room.name}, the whole room`}
                    >
                        <i aria-hidden="true" className="fas fa-up-down-left-right mr-1.5" />Move (arrow keys)
                    </button>
                    <button type="button" onClick={onRemove} className="text-sm text-gray-400 hover:text-red-400">
                        <i aria-hidden="true" className="fas fa-trash mr-1.5" />Remove room
                    </button>
                </div>
            )}
        </div>
    );
}

const PIN_KINDS = [
    { value: 'issue', label: 'Issue', icon: 'fa-triangle-exclamation', hint: 'Something wrong or not as drawn. It goes on the to-do list, in the room\'s zone.' },
    { value: 'photo', label: 'Photo', icon: 'fa-camera', hint: 'Where a photo of the project was taken.' },
    { value: 'note', label: 'Note', icon: 'fa-note-sticky', hint: 'Anything worth knowing at this spot.' },
];

/** Pin something at a point on the plan: an issue, a photo, or a note. */
function AddPinModal({ point, planId, photos, onClose }) {
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({ kind: 'issue', body: '', photo_id: '', x: 0, y: 0 });
    // The point goes with the form: set it each time the dialog opens at one.
    useEffect(() => {
        if (point) setData((d) => ({ ...d, x: point[0], y: point[1] }));
        // eslint-disable-next-line react-hooks/exhaustive-deps -- follow the point only
    }, [point]);
    const close = () => {
        onClose();
        reset();
        clearErrors();
    };
    const submit = (e) => {
        e.preventDefault();
        post(route('plan-pins.store', planId), {
            preserveScroll: true,
            onSuccess: close,
        });
    };
    const kind = PIN_KINDS.find((k) => k.value === data.kind);

    return (
        <Modal show={point !== null} onClose={close} maxWidth="lg">
            {point && (
                <div className="p-8">
                    <h2 className="text-xl font-bold text-white mb-6">Pin on the plan</h2>
                    <form onSubmit={submit} className="space-y-5">
                        <fieldset>
                            <legend id="pin-kind-label" className="block text-sm font-medium text-gray-300 mb-1.5">What is it?</legend>
                            <div role="radiogroup" aria-labelledby="pin-kind-label" aria-describedby="pin-kind-hint" className="grid grid-cols-3 gap-1 rounded-xl border border-white/10 bg-white/5 p-1 text-sm">
                                {PIN_KINDS.map((k) => (
                                    <button
                                        key={k.value}
                                        type="button"
                                        role="radio"
                                        aria-checked={data.kind === k.value}
                                        onClick={() => setData('kind', k.value)}
                                        className={`flex items-center justify-center gap-2 rounded-lg px-3 py-1.5 font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60 ${data.kind === k.value ? 'bg-gradient-to-r from-[rgb(139,0,0)] to-[rgb(220,20,60)] text-white' : 'text-gray-400 hover:text-white'}`}
                                    >
                                        <i aria-hidden="true" className={`fas ${k.icon}`} />{k.label}
                                    </button>
                                ))}
                            </div>
                            <p id="pin-kind-hint" className="text-xs text-gray-400 mt-1">{kind.hint}</p>
                            <InputError message={errors.kind || errors.x || errors.y} className="mt-1" />
                        </fieldset>
                        {data.kind === 'photo' ? (
                            <fieldset>
                                <legend id="pin-photo-label" className="block text-sm font-medium text-gray-300 mb-1.5">Photo</legend>
                                {photos.length === 0 ? (
                                    <p className="mt-2 text-sm text-white/50">
                                        This project has no photos yet. <Link href={route('photos.create')} className="text-[#DC143C] hover:text-white">Upload one</Link>, then come back.
                                    </p>
                                ) : (
                                    <div role="radiogroup" aria-labelledby="pin-photo-label" aria-describedby={errors.photo_id ? 'pin-photo-error' : undefined} className="mt-2 grid max-h-72 grid-cols-4 gap-2 overflow-y-auto sm:grid-cols-5">
                                        {photos.map((photo) => {
                                            const chosen = String(data.photo_id) === String(photo.id);
                                            return (
                                                <button
                                                    key={photo.id}
                                                    type="button"
                                                    role="radio"
                                                    aria-checked={chosen}
                                                    aria-label={photo.title || `Photo ${photo.id}`}
                                                    onClick={() => setData('photo_id', chosen ? '' : photo.id)}
                                                    className={`aspect-square overflow-hidden rounded-xl bg-white/5 transition focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60 ${chosen ? 'ring-2 ring-[#DC143C]' : 'opacity-80 hover:opacity-100'}`}
                                                >
                                                    {photo.thumb_url && <img loading="lazy" decoding="async" src={photo.thumb_url} alt="" className="h-full w-full object-cover" />}
                                                </button>
                                            );
                                        })}
                                    </div>
                                )}
                                <InputError id="pin-photo-error" message={errors.photo_id} className="mt-1" />
                            </fieldset>
                        ) : null}
                        <div>
                            <InputLabel htmlFor="pin-body" value={data.kind === 'photo' ? 'Note (optional)' : data.kind === 'issue' ? 'What\'s wrong?' : 'Note'} />
                            <TextArea
                                id="pin-body"
                                value={data.body}
                                onChange={(e) => setData('body', e.target.value)}
                                rows={3}
                                placeholder={data.kind === 'issue' ? 'Socket 20 cm left of where the drawing has it' : 'Septic tank lid under the paving here'}
                                aria-invalid={!!errors.body}
                                aria-describedby={errors.body ? 'pin-body-error' : undefined}
                                className="mt-1 block w-full"
                            />
                            <InputError id="pin-body-error" message={errors.body} className="mt-1" />
                        </div>
                        <div className="flex justify-end gap-3 pt-5 border-t border-white/10">
                            <Button variant="secondary" onClick={close} type="button">Cancel</Button>
                            <Button type="submit" disabled={processing}>
                                {processing ? 'Pinning...' : 'Pin It'}
                            </Button>
                        </div>
                    </form>
                </div>
            )}
        </Modal>
    );
}

/** A picked pin in the side panel: what it says, its photo or to-do, and resolve or remove. */
function PinDetails({ pin, roomName, editable, onClose }) {
    const meta = pinMeta(pin);
    const resolve = useAction(() => visit('patch', route('plan-pins.update', pin.id), { resolved: !pin.resolved }), { key: () => pin.id });
    const remove = useAction(() => visit('delete', route('plan-pins.destroy', pin.id)), {
        confirm: { title: 'Remove this pin?', message: pin.kind === 'issue' ? 'Its to-do stays on the list.' : 'It goes from the plan.', confirmLabel: 'Remove pin' },
        key: () => pin.id,
        onSuccess: onClose,
    });

    return (
        <div className="space-y-3 rounded-xl border border-[#DC143C]/40 bg-white/5 p-3">
            <p className="text-[11px] font-bold text-gray-500">{[meta.label, roomName].filter(Boolean).join(' · ')}</p>
            {pin.body && <p className="whitespace-pre-wrap text-sm text-gray-200">{pin.body}</p>}
            {pin.photo && (
                <Link href={route('photos.show', pin.photo.id)} className="block h-24 w-24 overflow-hidden rounded-xl bg-white/5">
                    {pin.photo.thumb_url && <img loading="lazy" decoding="async" src={pin.photo.thumb_url} alt={pin.photo.title || 'Pinned photo'} className="h-full w-full object-cover" />}
                </Link>
            )}
            {pin.task && (
                <Link href={route('tasks.index', { task: pin.task.id })} className="block text-sm text-[#DC143C] hover:text-white">
                    To-do: {pin.task.title}{pin.task.status === 'done' ? ' (ticked off)' : ''}
                </Link>
            )}
            {pin.user_name && <p className="text-xs text-white/45">Pinned by {pin.user_name}</p>}
            {editable && (
                <div className="flex flex-wrap gap-4">
                    {pin.kind !== 'photo' && (
                        <button type="button" onClick={() => resolve.run()} disabled={resolve.pending} className="text-sm text-gray-300 hover:text-white">
                            <i aria-hidden="true" className={`fas ${pin.resolved ? 'fa-rotate-left' : 'fa-check'} mr-1.5`} />{pin.resolved ? 'Reopen' : 'Mark Done'}
                        </button>
                    )}
                    <button type="button" onClick={() => remove.run()} className="text-sm text-gray-400 hover:text-red-400">
                        <i aria-hidden="true" className="fas fa-trash mr-1.5" />Remove pin
                    </button>
                </div>
            )}
        </div>
    );
}

/**
 * A floor plan and its rooms: read from the plan (by Claude), or drawn by hand;
 * each room is put in one of the project's zones (or gets one on save), and
 * coloured by how far that zone is.
 */
export default function FloorPlanShow({ plan, zones = [], photos = [], can = {} }) {
    const [rooms, setRooms] = useState(plan.rooms);
    const [openings, setOpenings] = useState(plan.openings ?? []);
    const [level, setLevel] = useState(plan.level ?? 0);
    const [selectedOpening, setSelectedOpening] = useState(null);
    const [openingKind, setOpeningKind] = useState('door');
    const pins = plan.pins ?? [];
    const [mode, setMode] = useState(plan.rooms.length ? 'pins' : 'rooms');
    const [selectedPin, setSelectedPin] = useState(null);
    const [placing, setPlacing] = useState(null);
    const [selected, setSelected] = useState(null);
    const [dirty, setDirty] = useState(false);
    const [makeZones, setMakeZones] = useState(true);
    // Server errors per room, by its place in the list ("rooms.2.name").
    const [roomErrors, setRoomErrors] = useState({});
    const [openingErrors, setOpeningErrors] = useState({});
    const [levelError, setLevelError] = useState(null);
    const zonesById = Object.fromEntries(zones.map((z) => [z.id, z]));
    const reading = plan.read_status === 'reading';
    useUnsavedChangesGuard(dirty);

    // What Claude read (or another person saved) replaces the rooms while nothing is being edited here.
    useEffect(() => {
        if (!dirty) {
            setRooms(plan.rooms);
            setOpenings(plan.openings ?? []);
            setLevel(plan.level ?? 0);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps -- follow the server's plan only
    }, [plan.rooms, plan.openings, plan.level]);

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
        setMode('rooms');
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
    const addOpening = (x, y) => {
        nextKey += 1;
        const opening = { key: `new-${Date.now()}-${nextKey}`, kind: openingKind, at: snapToWall([x, y], rooms, planRatio(plan)), width_m: null };
        setOpenings((list) => [...list, opening]);
        setSelectedOpening(opening.key);
        setDirty(true);
    };
    const changeOpening = (key, patch) => {
        setOpenings((list) => list.map((o) => (o.key === key ? { ...o, ...patch } : o)));
        setDirty(true);
    };
    const removeOpening = (key) => {
        setOpenings((list) => list.filter((o) => o.key !== key));
        setSelectedOpening(null);
        setDirty(true);
    };

    const save = useAction(
        () => visit('patch', route('floor-plans.update', plan.id), {
            rooms: rooms.map(({ key, name, zone_id, area_m2, outline }) => ({ key: key.startsWith('new-') ? null : key, name, zone_id, area_m2, outline })),
            openings: openings.map(({ key, kind, at, width_m }) => ({ key: key.startsWith('new-') ? null : key, kind, at, width_m })),
            level,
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
                const byOpening = {};
                Object.entries(err?.errors || {}).forEach(([field, message]) => {
                    const match = field.match(/^openings\.(\d+)\.(kind|width_m|at)/);
                    if (match) (byOpening[openings[match[1]]?.key] ??= {})[match[2]] = message;
                });
                setOpeningErrors(byOpening);
                const firstOpening = Object.keys(byOpening)[0];
                setLevelError(err?.errors?.level ?? null);
                // Show the panel the error is in.
                if (first || err?.errors?.level) setMode('rooms');
                else if (firstOpening) {
                    setMode('openings');
                    setSelectedOpening(firstOpening);
                }
            },
            onSuccess: (page) => {
                setRoomErrors({});
                setOpeningErrors({});
                setLevelError(null);
                setDirty(false);
                setSelected(null);
                setSelectedOpening(null);
                if (page?.props?.plan) {
                    setRooms(page.props.plan.rooms);
                    setOpenings(page.props.plan.openings ?? []);
                }
            },
        },
    );
    const read = useAction(() => visit('post', route('floor-plans.read', plan.id)), {
        confirm: rooms.length ? { title: 'Read the rooms again?', message: 'The rooms, doors and windows read from the plan replace those marked now.', confirmLabel: 'Read rooms' } : undefined,
        key: () => 'read',
        onSuccess: () => setDirty(false),
    });
    const destroy = useAction(() => visit('delete', route('floor-plans.destroy', plan.id)), {
        confirm: { title: `Delete "${plan.title}"?`, message: 'The plan and its rooms go; the zones and everything in them stay.', confirmLabel: 'Delete plan' },
        key: () => 'delete',
        onSuccess: () => setDirty(false),
    });

    const linked = rooms.filter((r) => r.zone_id).length;
    const roomName = (key) => rooms.find((r) => r.key === key)?.name;
    const openIssues = pins.filter((p) => p.kind === 'issue' && !p.resolved).length;
    // Pins grouped by the room they fall in, rooms in plan order, then those in no room.
    const pinGroups = [...rooms.map((r) => ({ key: r.key, name: r.name })), { key: null, name: 'Not in a room' }]
        .map((g) => ({ ...g, pins: pins.filter((p) => (p.room_key ?? null) === g.key || (g.key === null && p.room_key && !rooms.some((r) => r.key === p.room_key))) }))
        .filter((g) => g.pins.length > 0);

    // The room a door or window is in: the room around it, else the room whose wall it is on.
    const roomOf = (at) => (rooms.find((r) => insideOutline(at, r.outline)) ?? nearestWall(at, rooms, planRatio(plan), 0.01)?.room)?.name;
    const openingsPanel = (
        <div className="space-y-4">
            {can.update && (
                <fieldset>
                    <legend id="opening-kind-label" className="block text-sm font-medium text-gray-300 mb-1.5">What does a click add?</legend>
                    <div role="radiogroup" aria-labelledby="opening-kind-label" aria-describedby="opening-kind-hint" className="grid grid-cols-2 gap-1 rounded-xl border border-white/10 bg-white/5 p-1 text-sm">
                        {OPENING_KINDS.map((k) => (
                            <button
                                key={k.value}
                                type="button"
                                role="radio"
                                aria-checked={openingKind === k.value}
                                onClick={() => setOpeningKind(k.value)}
                                className={`flex items-center justify-center gap-2 rounded-lg px-3 py-1.5 font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60 ${openingKind === k.value ? 'bg-gradient-to-r from-[rgb(139,0,0)] to-[rgb(220,20,60)] text-white' : 'text-gray-400 hover:text-white'}`}
                            >
                                <i aria-hidden="true" className={`fas ${k.icon}`} />{k.label}
                            </button>
                        ))}
                    </div>
                    <p id="opening-kind-hint" className="text-xs text-gray-400 mt-1">It goes onto the nearest wall. The 3D view leaves a gap there.</p>
                </fieldset>
            )}
            {openings.length === 0 ? (
                <p className="text-sm text-white/50">No doors or windows yet.{can.update ? ` Choose Door or Window, then click the wall where it is.${can.read ? ' Read Rooms also finds them on the plan.' : ''}` : ''}</p>
            ) : (
                <ul className="space-y-1.5">
                    {openings.map((o) => {
                        const kind = OPENING_KINDS.find((k) => k.value === o.kind) ?? OPENING_KINDS[0];
                        const id = `opening-${o.key}`;
                        const room = roomOf(o.at);
                        return (
                            <li key={o.key}>
                                {o.key === selectedOpening ? (
                                    <div className="space-y-3 rounded-xl border border-[#DC143C]/40 bg-white/5 p-3">
                                        <p className="text-[11px] font-bold text-gray-500">{[openingName(o, openings), room].filter(Boolean).join(' · ')}</p>
                                        <div>
                                            <InputLabel htmlFor={`${id}-kind`} value="Kind" />
                                            <SelectInput id={`${id}-kind`} value={o.kind} disabled={!can.update} onChange={(e) => changeOpening(o.key, { kind: e.target.value })} aria-invalid={!!openingErrors[o.key]?.kind} aria-describedby={openingErrors[o.key]?.kind ? `${id}-kind-error` : undefined} className="mt-1 block w-full">
                                                {OPENING_KINDS.map((k) => <option key={k.value} value={k.value}>{k.label}</option>)}
                                            </SelectInput>
                                            <InputError id={`${id}-kind-error`} message={openingErrors[o.key]?.kind || openingErrors[o.key]?.at} className="mt-1" />
                                        </div>
                                        <div>
                                            <InputLabel htmlFor={`${id}-width`} value="Width (m)" />
                                            <TextInput id={`${id}-width`} type="number" min="0.3" max="6" step="0.05" value={o.width_m ?? ''} disabled={!can.update} onChange={(e) => changeOpening(o.key, { width_m: e.target.value === '' ? null : Number(e.target.value) })} placeholder={`${OPENING_WIDTH_M[o.kind]} if not given`} aria-invalid={!!openingErrors[o.key]?.width_m} aria-describedby={openingErrors[o.key]?.width_m ? `${id}-width-error` : undefined} className="mt-1 block w-full" />
                                            <InputError id={`${id}-width-error`} message={openingErrors[o.key]?.width_m} className="mt-1" />
                                        </div>
                                        {can.update && (
                                            <button type="button" onClick={() => removeOpening(o.key)} className="text-sm text-gray-400 hover:text-red-400">
                                                <i aria-hidden="true" className="fas fa-trash mr-1.5" />Remove {kind.label.toLowerCase()}
                                            </button>
                                        )}
                                    </div>
                                ) : (
                                    <button type="button" onClick={() => setSelectedOpening(o.key)} className="flex w-full items-center gap-2 rounded-xl px-3 py-2 text-left text-sm text-gray-300 transition hover:bg-white/5 hover:text-white">
                                        <span aria-hidden="true" className={`flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[10px] text-white ${o.kind === 'window' ? 'bg-indigo-600' : 'bg-stone-600'}`}><i className={`fas ${kind.icon}`} /></span>
                                        <span className="min-w-0 flex-1 truncate">{openingName(o, openings)}</span>
                                        <span className="shrink-0 text-xs text-white/40">{room ?? 'Not in a room'}</span>
                                    </button>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );

    const pinsPanel = (
        <div className="space-y-4">
            {pins.length === 0 && (
                <p className="text-sm text-white/50">
                    No pins yet. {can.update ? 'Click the plan where something is: an issue, a photo taken there, or a note. Or, from the keyboard, move to the plan, aim with the arrow keys and press Enter.' : ''}
                </p>
            )}
            {pinGroups.map((group) => (
                <section key={group.key ?? 'none'}>
                    <h3 className="mb-1.5 text-[11px] font-bold text-gray-500">{group.name}</h3>
                    <ul className="space-y-1.5">
                        {group.pins.map((pin) => (
                            <li key={pin.id}>
                                {pin.id === selectedPin ? (
                                    <PinDetails pin={pin} roomName={roomName(pin.room_key)} editable={can.update} onClose={() => setSelectedPin(null)} />
                                ) : (
                                    <PinRow pin={pin} onSelect={setSelectedPin} />
                                )}
                            </li>
                        ))}
                    </ul>
                </section>
            ))}
        </div>
    );

    return (
        <AuthenticatedLayout>
            <DetailPage
                title={plan.title}
                subtitle={plan.project_name}
                parent={{ label: 'Floor plans', href: route('floor-plans.index') }}
                summary={[
                    { label: 'Rooms', value: rooms.length, icon: 'fa-vector-square' },
                    { label: 'In a zone', value: `${linked}/${rooms.length}`, icon: 'fa-border-all' },
                    { label: 'Open issues', value: openIssues, icon: 'fa-triangle-exclamation', hint: `${pins.length} pin${pins.length === 1 ? '' : 's'}` },
                ]}
                main={{ title: 'Plan', icon: 'fa-map' }}
                details={mode === 'pins' ? {
                    title: 'Pins',
                    icon: 'fa-map-pin',
                    subtitle: can.update ? 'Click the plan to pin something' : undefined,
                    content: pinsPanel,
                } : mode === 'openings' ? {
                    title: 'Doors & windows',
                    icon: 'fa-door-open',
                    subtitle: can.update ? 'Click a wall to add one' : undefined,
                    content: openingsPanel,
                } : {
                    title: 'Rooms',
                    icon: 'fa-vector-square',
                    subtitle: can.update ? 'Pick a room on the plan or here' : undefined,
                    content: (
                        <div className="space-y-3">
                            <div>
                                <InputLabel htmlFor="plan-level" value="Floor" />
                                <SelectInput id="plan-level" value={level} disabled={!can.update} onChange={(e) => { setLevel(Number(e.target.value)); setDirty(true); }} aria-invalid={!!levelError} aria-describedby={levelError ? 'plan-level-error' : 'plan-level-hint'} className="mt-1 block w-full">
                                    {LEVELS.map((l) => <option key={l} value={l}>{levelName(l)}</option>)}
                                </SelectInput>
                                <InputError id="plan-level-error" message={levelError} className="mt-1" />
                                <p id="plan-level-hint" className="mt-1 text-xs text-white/50">The 3D view stacks the project&apos;s plans by floor.</p>
                            </div>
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
                    rooms.length > 0 && { id: '3d', label: '3D View', icon: 'fa-cube', href: route('floor-plans.3d', plan.id) },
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
                    <div role="group" aria-label="Show on the plan" className="flex flex-wrap items-center gap-2">
                        {[{ value: 'pins', label: 'Pins', icon: 'fa-map-pin' }, { value: 'rooms', label: 'Rooms', icon: 'fa-vector-square' }, { value: 'openings', label: 'Doors & windows', icon: 'fa-door-open' }].map((m) => (
                            <button
                                key={m.value}
                                type="button"
                                onClick={() => setMode(m.value)}
                                aria-pressed={mode === m.value}
                                className={`flex items-center gap-2 rounded-xl px-3 py-1.5 text-sm transition ${mode === m.value ? 'bg-white/10 text-white' : 'text-gray-400 hover:bg-white/5 hover:text-gray-200'}`}
                            >
                                <i aria-hidden="true" className={`fas ${m.icon} text-xs`} />{m.label}
                            </button>
                        ))}
                    </div>
                    {mode === 'pins' && dirty && (
                        <p className="text-xs text-amber-300">Save the rooms first, so new pins land in the right room.</p>
                    )}
                    <Editor
                        plan={plan}
                        rooms={rooms}
                        zonesById={zonesById}
                        selected={selected}
                        onSelect={setSelected}
                        onChange={change}
                        editable={can.update}
                        mode={mode}
                        pins={pins}
                        selectedPin={selectedPin}
                        onSelectPin={setSelectedPin}
                        onPlace={(x, y) => (mode === 'openings' ? addOpening(x, y) : setPlacing([Math.round(x * 10000) / 10000, Math.round(y * 10000) / 10000]))}
                        openings={openings}
                        selectedOpening={selectedOpening}
                        onSelectOpening={setSelectedOpening}
                        onMoveOpening={(key, at) => changeOpening(key, { at })}
                        onRemoveOpening={removeOpening}
                    />
                    <PlanLegend />
                </div>
            </DetailPage>

            {can.update && <AddPinModal point={placing} planId={plan.id} photos={photos} onClose={() => setPlacing(null)} />}
        </AuthenticatedLayout>
    );
}
