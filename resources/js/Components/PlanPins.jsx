import { Link } from '@inertiajs/react';

/** How each kind of pin shows: its icon, colours and name. */
export function pinMeta(pin) {
    if (pin.kind === 'issue') {
        return pin.resolved
            ? { icon: 'fa-check', bg: 'bg-emerald-600', label: 'Issue, done' }
            : { icon: 'fa-triangle-exclamation', bg: 'bg-rose-600', label: 'Issue' };
    }
    if (pin.kind === 'photo') return { icon: 'fa-camera', bg: 'bg-sky-600', label: 'Photo' };
    return { icon: 'fa-note-sticky', bg: pin.resolved ? 'bg-slate-500' : 'bg-amber-500', label: pin.resolved ? 'Note, done' : 'Note' };
}

/** What a pin says, in a line: its text, or its photo's title. */
export function pinText(pin) {
    return pin.body || pin.photo?.title || pinMeta(pin).label;
}

/** Where a pin leads: its to-do, its photo, or nowhere. */
export function pinHref(pin) {
    if (pin.kind === 'issue' && pin.task) return route('tasks.index', { task: pin.task.id });
    if (pin.kind === 'photo' && pin.photo) return route('photos.show', pin.photo.id);
    return null;
}

/**
 * A pin on the plan, at its point. A button where the page picks pins
 * (`onSelect`), a link to what it points at elsewhere, else a marker.
 */
export function PinMarker({ pin, selected = false, onSelect }) {
    const meta = pinMeta(pin);
    const style = { left: `${pin.x * 100}%`, top: `${pin.y * 100}%` };
    const classes = `absolute flex h-7 w-7 -translate-x-1/2 -translate-y-full items-center justify-center rounded-full rounded-bl-none border-2 border-white text-xs text-white shadow-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60 ${meta.bg} ${selected ? 'ring-2 ring-[#DC143C] scale-110' : ''}`;
    const label = `${meta.label}: ${pinText(pin)}`;
    const icon = <i aria-hidden="true" className={`fas ${meta.icon}`} />;

    if (onSelect) {
        return (
            <button type="button" style={style} className={classes} aria-label={label} aria-pressed={selected} title={label} onClick={(e) => { e.stopPropagation(); onSelect(pin.id); }}>
                {icon}
            </button>
        );
    }
    const href = pinHref(pin);
    return href ? (
        <Link href={href} style={style} className={classes} aria-label={label} title={label}>{icon}</Link>
    ) : (
        <span style={style} className={classes} role="img" aria-label={label} title={label}>{icon}</span>
    );
}

/** A pin in a list: its marker colour, what it says, and where it leads. */
export function PinRow({ pin, roomName, selected = false, onSelect }) {
    const meta = pinMeta(pin);
    const body = (
        <>
            <span aria-hidden="true" className={`flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[10px] text-white ${meta.bg}`}>
                <i className={`fas ${meta.icon}`} />
            </span>
            <span className="min-w-0 flex-1">
                <span className={`block truncate text-sm font-medium ${pin.resolved ? 'text-white/50 line-through' : 'text-white'}`}>{pinText(pin)}</span>
                <span className="block truncate text-xs text-white/45">{[meta.label, roomName].filter(Boolean).join(' · ')}</span>
            </span>
        </>
    );
    const base = 'flex w-full items-center gap-3 rounded-xl bg-white/5 p-3 text-left transition';
    const classes = `${base} ${selected ? 'bg-white/10' : 'hover:bg-white/10'}`;
    if (onSelect) {
        return <button type="button" onClick={() => onSelect(pin.id)} className={classes}>{body}</button>;
    }
    const href = pinHref(pin);
    return href ? <Link href={href} className={classes}>{body}</Link> : <div className={base}>{body}</div>;
}
