import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import DashboardPage from '@/Components/DashboardPage';
import EmptyState from '@/Components/EmptyState';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';
import SelectInput from '@/Components/SelectInput';
import TextArea from '@/Components/TextArea';
import useAction, { visit } from '@/Hooks/useAction';
import useActiveProjectId from '@/Hooks/useActiveProjectId';
import useVisibleActions, { editableProjects } from '@/Hooks/useVisibleActions';
import { rootBreadcrumbs } from '@/Config/navigation';
import formatDate from '@/Utils/formatDate';

const VIEWS = [
    { id: 'all', label: 'Everything', icon: 'fa-layer-group' },
    { id: 'events', label: 'Meetings & flights', icon: 'fa-people-group', group: 'Only' },
    { id: 'tasks', label: 'To-dos', icon: 'fa-list-check', group: 'Only' },
    { id: 'phases', label: 'Timeline phases', icon: 'fa-flag', group: 'Only' },
];

const KIND_LABELS = { meeting: 'Meeting', site_visit: 'Site visit', inspection: 'Inspection', delivery: 'Delivery', flight: 'Flight', other: 'Other' };
const KIND_ICONS = { meeting: 'fa-people-group', site_visit: 'fa-helmet-safety', inspection: 'fa-clipboard-check', delivery: 'fa-truck', flight: 'fa-plane-departure', other: 'fa-calendar' };

// Item colours, as Timeline marks its kinds: the brand red for events, yellow for to-dos, purple for phases.
const ITEM_STYLES = {
    event: 'bg-[#8B0000]/30 text-red-200 border-l-2 border-[#DC143C]',
    task: 'bg-yellow-500/10 text-yellow-300 border-l-2 border-yellow-500',
    taskDone: 'bg-white/5 text-gray-400 line-through border-l-2 border-white/20',
    phase: 'bg-purple-500/10 text-purple-300 border-l-2 border-purple-500',
};

const REMINDER_OPTIONS = [
    { value: 'default', label: 'Usual for this kind (a day before, and an hour before)' },
    { value: '1440,60', label: 'A day before and an hour before' },
    { value: '1440,180', label: 'A day before and three hours before' },
    { value: '60', label: 'An hour before' },
    { value: '15', label: '15 minutes before' },
    { value: '', label: 'No reminders' },
];

const RESPONSES = [
    { value: 'accepted', label: 'Going', icon: 'fa-check' },
    { value: 'tentative', label: 'Maybe', icon: 'fa-question' },
    { value: 'declined', label: "Can't go", icon: 'fa-xmark' },
];

const WEEKDAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

const addDays = (iso, n) => {
    const d = new Date(`${iso}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + n);
    return d.toISOString().slice(0, 10);
};
const monthShift = (month, n) => {
    const [y, m] = month.split('-').map(Number);
    const d = new Date(Date.UTC(y, m - 1 + n, 1));
    return d.toISOString().slice(0, 7);
};
const monthTitle = (month) => new Date(`${month}-01T00:00:00`).toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
const dayTitle = (iso) => new Date(`${iso}T00:00:00`).toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long' });

const blankEvent = (projectId, date) => ({
    project_id: projectId,
    title: '',
    kind: 'meeting',
    starts_on: date,
    all_day: false,
    starts_time: '09:00',
    ends_time: '10:00',
    location: '',
    description: '',
    attendee_ids: [],
    reminders: 'default',
});

/** One day's items in the order they happen: all-day first, then by time. */
function itemsByDay({ events, tasks, phases, range, view }) {
    const days = {};
    const add = (date, item) => {
        if (date < range.from || date > range.to) return;
        (days[date] ||= []).push(item);
    };
    if (view === 'all' || view === 'events') events.forEach((e) => add(e.date, { type: 'event', id: `e${e.id}`, time: e.all_day ? '' : e.start_time, label: e.title, item: e }));
    if (view === 'all' || view === 'tasks') tasks.forEach((t) => add(t.date, { type: t.status === 'done' ? 'taskDone' : 'task', id: `t${t.id}`, time: t.time || '23:59', label: t.title, item: t }));
    if (view === 'all' || view === 'phases') {
        phases.forEach((p) => {
            for (let d = p.start < range.from ? range.from : p.start; d <= p.end && d <= range.to; d = addDays(d, 1)) {
                add(d, { type: 'phase', id: `p${p.id}-${d}`, time: '', label: p.title, item: p });
            }
        });
    }
    Object.values(days).forEach((list) => list.sort((a, b) => (a.time || '').localeCompare(b.time || '')));
    return days;
}

function DayItem({ entry, compact = false }) {
    return (
        <span className={`block truncate rounded px-1.5 py-0.5 text-xs ${ITEM_STYLES[entry.type]}`}>
            {!compact && entry.time && entry.time !== '23:59' && <span className="mr-1 opacity-75">{entry.time}</span>}
            {entry.label}
        </span>
    );
}

export default function CalendarIndex({ month, today, range, events = [], tasks = [], phases = [], projects = [], members = {}, kinds = [], google = {} }) {
    const [activeProjectId] = useActiveProjectId();
    const { canEdit, visible } = useVisibleActions();
    const [view, setView] = useState('all');
    const [openDay, setOpenDay] = useState(null);
    const [editing, setEditing] = useState(null); // null, 'new', or an event
    const writable = editableProjects(projects);
    const defaultProjectId = writable.some((p) => String(p.id) === String(activeProjectId)) ? activeProjectId : (writable[0]?.id ?? '');
    const form = useForm(blankEvent(defaultProjectId, today));

    const inProject = (x) => !activeProjectId || String(x.project_id) === String(activeProjectId);
    const scoped = useMemo(() => ({
        events: events.filter((e) => !e.project_id || inProject(e)),
        tasks: tasks.filter(inProject),
        phases: phases.filter(inProject),
    }), [events, tasks, phases, activeProjectId]);

    const days = useMemo(() => itemsByDay({ ...scoped, range, view }), [scoped, range, view]);

    const weeks = useMemo(() => {
        const out = [];
        for (let d = range.from; d <= range.to; d = addDays(d, 7)) out.push([0, 1, 2, 3, 4, 5, 6].map((i) => addDays(d, i)));
        return out;
    }, [range]);
    // The same days the grid shows, so the next week's meetings aren't hidden at a month's end.
    const daysWithItems = weeks.flat().filter((d) => days[d]?.length);

    const openNew = (date = today) => {
        form.clearErrors();
        form.setData(blankEvent(defaultProjectId, date));
        setOpenDay(null);
        setEditing('new');
    };
    const openEdit = (event) => {
        form.clearErrors();
        form.setData({
            project_id: event.project_id,
            title: event.title,
            kind: event.kind,
            starts_on: event.date,
            all_day: event.all_day,
            starts_time: event.start_time || '09:00',
            ends_time: event.end_time || '',
            location: event.location || '',
            description: event.description || '',
            attendee_ids: event.attendees.map((a) => a.id),
            reminders: event.reminders == null ? 'default' : event.reminders.join(','),
        });
        setOpenDay(null);
        setEditing(event);
    };
    const closeForm = () => setEditing(null);

    const submit = (e) => {
        e.preventDefault();
        form.transform((data) => {
            const payload = { ...data, ends_time: data.all_day ? null : (data.ends_time || null), starts_time: data.all_day ? null : data.starts_time };
            if (data.reminders === 'default') delete payload.reminders;
            else payload.reminders = data.reminders === '' ? [] : data.reminders.split(',').map(Number);
            if (editing !== 'new') delete payload.project_id;
            return payload;
        });
        const options = { preserveScroll: true, onSuccess: closeForm };
        if (editing === 'new') form.post(route('events.store'), options);
        else form.patch(route('events.update', editing.id), options);
    };

    const respond = useAction((event, response) => visit('post', route('events.respond', event.id), { response }), { key: (event) => event.id });
    const cancel = useAction((event) => visit('delete', route('events.destroy', event.id)), {
        confirm: 'Cancel this? Everyone invited is told.',
        key: (event) => event.id,
        onSuccess: () => setOpenDay(null),
    });

    const toggleAttendee = (id) => {
        const ids = form.data.attendee_ids.includes(id) ? form.data.attendee_ids.filter((x) => x !== id) : [...form.data.attendee_ids, id];
        form.setData('attendee_ids', ids);
    };

    const people = members[form.data.project_id] || [];
    const dayEntries = openDay ? days[openDay] || [] : [];

    return (
        <AuthenticatedLayout>
            <Head title="Calendar" />

            <DashboardPage
                hero={{
                    title: monthTitle(month),
                    subtitle: 'Meetings, site visits, flights, to-dos when they are due, and the timeline',
                    breadcrumbs: [...rootBreadcrumbs(), { label: 'Calendar' }],
                    actions: (
                        <>
                            <Button as="link" variant="secondary" href={route('calendar.index', { date: monthShift(month, -1) })} aria-label="Previous month">
                                <i aria-hidden="true" className="fas fa-chevron-left" />
                            </Button>
                            <Button as="link" variant="secondary" href={route('calendar.index')}>Today</Button>
                            <Button as="link" variant="secondary" href={route('calendar.index', { date: monthShift(month, 1) })} aria-label="Next month">
                                <i aria-hidden="true" className="fas fa-chevron-right" />
                            </Button>
                        </>
                    ),
                }}
                panel={{
                    id: 'calendar',
                    title: 'Calendar',
                    icon: 'fa-calendar-days',
                    subtitle: 'What the month shows',
                    items: VIEWS.map((v) => ({ id: v.id, label: v.label, icon: v.icon, group: v.group })),
                    activeId: view,
                    onChange: setView,
                }}
                toolbar={{
                    actions: visible([{ id: 'new', label: 'New Meeting', icon: 'fa-plus', onClick: () => openNew(), variant: 'primary' }]),
                }}
            >
                {google.available && (
                    <div className="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-white/10 bg-white/[0.03] px-4 py-3 text-sm">
                        <i aria-hidden="true" className="fab fa-google text-gray-400" />
                        {google.account ? (
                            <span className={google.account.error ? 'text-amber-300' : 'text-gray-300'}>
                                {google.account.error || `In step with Google Calendar (${google.account.google_email})`}
                            </span>
                        ) : (
                            <span className="text-gray-400">See these in Google Calendar, and change them there too.</span>
                        )}
                        <Link href={route('settings', { section: 'google' })} className="ml-auto text-gray-300 underline-offset-2 hover:text-white hover:underline">
                            {google.account ? 'Google settings' : 'Connect Google Calendar'}
                        </Link>
                    </div>
                )}

                {/* The month, from a tablet up */}
                <div className="hidden md:block bg-surface-panel/90 border border-white/[0.08] rounded-2xl overflow-hidden">
                    <div className="grid grid-cols-7 border-b border-white/10">
                        {WEEKDAYS.map((d) => <div key={d} className="px-3 py-2 text-xs font-medium text-gray-400">{d}</div>)}
                    </div>
                    {weeks.map((week) => (
                        <div key={week[0]} className="grid grid-cols-7 border-b border-white/5 last:border-b-0">
                            {week.map((date) => {
                                const entries = days[date] || [];
                                const outside = !date.startsWith(month);
                                return (
                                    <button
                                        key={date}
                                        type="button"
                                        onClick={() => setOpenDay(date)}
                                        aria-label={`${dayTitle(date)}${entries.length ? `, ${entries.length} item${entries.length > 1 ? 's' : ''}` : ''}`}
                                        className={`min-h-[7rem] border-r border-white/5 last:border-r-0 p-2 text-left align-top transition hover:bg-white/5 focus:outline-none focus:ring-2 focus:ring-inset focus:ring-[#DC143C] ${outside ? 'bg-black/20' : ''}`}
                                    >
                                        <span className={`mb-1 inline-flex h-6 w-6 items-center justify-center rounded-full text-xs ${
                                            date === today ? 'bg-[#DC143C] font-bold text-white' : outside ? 'text-gray-500' : 'text-gray-300'
                                        }`}>
                                            {Number(date.slice(8))}
                                        </span>
                                        <span className="block space-y-1">
                                            {entries.slice(0, 3).map((entry) => <DayItem key={entry.id} entry={entry} />)}
                                            {entries.length > 3 && <span className="block px-1.5 text-xs text-gray-400">{entries.length - 3} more</span>}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                    ))}
                </div>

                {/* The month as a list, on phones */}
                <div className="md:hidden">
                    {daysWithItems.length === 0 ? (
                        <EmptyState
                            icon="fa-calendar-days"
                            title="Nothing this month"
                            message="Meetings, flights and to-dos with a date show here."
                            action={canEdit ? { label: 'New Meeting', onClick: () => openNew() } : undefined}
                        />
                    ) : (
                        <ul className="space-y-3">
                            {daysWithItems.map((date) => (
                                <li key={date}>
                                    <button type="button" onClick={() => setOpenDay(date)} className="w-full text-left bg-surface-panel/90 border border-white/[0.08] rounded-2xl p-4 hover:border-white/20 transition">
                                        <span className={`block text-sm font-semibold ${date === today ? 'text-[#DC143C]' : 'text-white'}`}>{dayTitle(date)}</span>
                                        <span className="mt-2 block space-y-1">
                                            {days[date].map((entry) => <DayItem key={entry.id} entry={entry} />)}
                                        </span>
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </DashboardPage>

            {/* One day */}
            <Modal show={openDay !== null} onClose={() => setOpenDay(null)} maxWidth="lg">
                {openDay && (
                    <div className="p-8">
                        <h2 className="text-xl font-bold text-white mb-6 pr-8">{dayTitle(openDay)}</h2>
                        {dayEntries.length === 0 ? (
                            <p className="text-sm text-gray-400 mb-6">Nothing on this day.</p>
                        ) : (
                            <ul className="space-y-3 mb-6">
                                {dayEntries.map((entry) => (
                                    <li key={entry.id} className="rounded-xl border border-white/10 bg-white/[0.03] p-4">
                                        {entry.type === 'event' ? (
                                            <EventDetails
                                                event={entry.item}
                                                onRespond={(response) => respond.run(entry.item, response)}
                                                responding={respond.isPending(entry.item.id)}
                                                onEdit={() => openEdit(entry.item)}
                                                onCancel={() => cancel.run(entry.item)}
                                            />
                                        ) : entry.type === 'phase' ? (
                                            <div>
                                                <p className="text-xs font-medium text-purple-300"><i aria-hidden="true" className="fas fa-flag mr-1.5" />Timeline phase · {entry.item.project_name}</p>
                                                <Link href={route('timeline.show', entry.item.id)} className="mt-1 block font-medium text-white hover:text-red-400 transition">{entry.item.title}</Link>
                                                <p className="mt-1 text-sm text-gray-400">{formatDate(entry.item.start)} – {formatDate(entry.item.end)}</p>
                                            </div>
                                        ) : (
                                            <div>
                                                <p className="text-xs font-medium text-yellow-300"><i aria-hidden="true" className="fas fa-list-check mr-1.5" />To-do{entry.item.time ? ` · due ${entry.item.time}` : ''} · {entry.item.project_name}</p>
                                                <Link href={route('tasks.index', { task: entry.item.id })} className={`mt-1 block font-medium hover:text-red-400 transition ${entry.type === 'taskDone' ? 'text-gray-400 line-through' : 'text-white'}`}>{entry.item.title}</Link>
                                                {entry.item.assignee_name && <p className="mt-1 text-sm text-gray-400"><i aria-hidden="true" className="fas fa-user mr-1.5" />{entry.item.assignee_name}</p>}
                                            </div>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                        {canEdit && writable.length > 0 && (
                            <div className="flex justify-end border-t border-white/10 pt-5">
                                <Button type="button" onClick={() => openNew(openDay)}><i aria-hidden="true" className="fas fa-plus mr-1.5" />New meeting on this day</Button>
                            </div>
                        )}
                    </div>
                )}
            </Modal>

            {/* Schedule or change a meeting */}
            <Modal show={editing !== null} onClose={closeForm} maxWidth="lg">
                <div className="p-8">
                    <h2 className="text-xl font-bold text-white mb-6">{editing === 'new' ? 'New meeting' : 'Change meeting'}</h2>
                    <form onSubmit={submit} className="space-y-5">
                        <div>
                            <InputLabel htmlFor="event-title" value="What is it?" />
                            <TextInput id="event-title" autoFocus value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} aria-invalid={!!form.errors.title} aria-describedby={form.errors.title ? 'event-title-error' : undefined} placeholder="Meeting with the team" className="mt-1 block w-full" />
                            <InputError id="event-title-error" message={form.errors.title} className="mt-1" />
                        </div>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <InputLabel htmlFor="event-kind" value="Kind" />
                                <SelectInput id="event-kind" value={form.data.kind} onChange={(e) => form.setData('kind', e.target.value)} className="mt-1 block w-full">
                                    {(kinds.length ? kinds : Object.keys(KIND_LABELS)).map((k) => <option key={k} value={k}>{KIND_LABELS[k] || k}</option>)}
                                </SelectInput>
                            </div>
                            {editing === 'new' && (
                                <div>
                                    <InputLabel htmlFor="event-project" value="Project" />
                                    <SelectInput id="event-project" value={form.data.project_id} onChange={(e) => form.setData({ ...form.data, project_id: e.target.value, attendee_ids: [] })} aria-invalid={!!form.errors.project_id} aria-describedby={form.errors.project_id ? 'event-project-error' : undefined} className="mt-1 block w-full">
                                        <option value="">Choose a project</option>
                                        {writable.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                                    </SelectInput>
                                    <InputError id="event-project-error" message={form.errors.project_id} className="mt-1" />
                                </div>
                            )}
                        </div>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                            <div>
                                <InputLabel htmlFor="event-date" value="Day" />
                                <TextInput id="event-date" type="date" value={form.data.starts_on} onChange={(e) => form.setData('starts_on', e.target.value)} aria-invalid={!!form.errors.starts_on} aria-describedby={form.errors.starts_on ? 'event-date-error' : undefined} className="mt-1 block w-full" />
                                <InputError id="event-date-error" message={form.errors.starts_on} className="mt-1" />
                            </div>
                            {!form.data.all_day && (
                                <>
                                    <div>
                                        <InputLabel htmlFor="event-start" value="From" />
                                        <TextInput id="event-start" type="time" value={form.data.starts_time} onChange={(e) => form.setData('starts_time', e.target.value)} aria-invalid={!!form.errors.starts_time} aria-describedby={form.errors.starts_time ? 'event-start-error' : undefined} className="mt-1 block w-full" />
                                        <InputError id="event-start-error" message={form.errors.starts_time} className="mt-1" />
                                    </div>
                                    <div>
                                        <InputLabel htmlFor="event-end" value="To" />
                                        <TextInput id="event-end" type="time" value={form.data.ends_time} onChange={(e) => form.setData('ends_time', e.target.value)} aria-invalid={!!form.errors.ends_time} aria-describedby={form.errors.ends_time ? 'event-end-error' : undefined} className="mt-1 block w-full" />
                                        <InputError id="event-end-error" message={form.errors.ends_time} className="mt-1" />
                                    </div>
                                </>
                            )}
                        </div>
                        <label className="flex items-center gap-2 text-sm text-gray-300">
                            <input type="checkbox" checked={form.data.all_day} onChange={(e) => form.setData('all_day', e.target.checked)} className="rounded border-gray-400 bg-white/5 text-[#DC143C] focus:ring-[#DC143C]" />
                            All day
                        </label>
                        <div>
                            <InputLabel htmlFor="event-location" value="Where" />
                            <TextInput id="event-location" value={form.data.location} onChange={(e) => form.setData('location', e.target.value)} aria-invalid={!!form.errors.location} aria-describedby={form.errors.location ? 'event-location-error' : undefined} placeholder="The site, the office, a link" className="mt-1 block w-full" />
                            <InputError id="event-location-error" message={form.errors.location} className="mt-1" />
                        </div>
                        <fieldset>
                            <legend className="block text-sm font-medium text-gray-300 mb-1.5">Who's invited</legend>
                            {people.length === 0 ? (
                                <p className="text-sm text-gray-400">Choose a project to see its people.</p>
                            ) : (
                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                    {people.map((person) => (
                                        <label key={person.id} className="flex items-center gap-2 rounded-xl border border-white/10 bg-white/[0.03] px-3 py-2 text-sm text-gray-200">
                                            <input type="checkbox" checked={form.data.attendee_ids.includes(person.id)} onChange={() => toggleAttendee(person.id)} className="rounded border-gray-400 bg-white/5 text-[#DC143C] focus:ring-[#DC143C]" />
                                            {person.name}
                                        </label>
                                    ))}
                                </div>
                            )}
                            <InputError message={form.errors.attendee_ids} className="mt-1" />
                            <p className="mt-1.5 text-xs text-gray-400">Each person gets an email invite they can add to their own calendar.</p>
                        </fieldset>
                        <div>
                            <InputLabel htmlFor="event-reminders" value="Email reminders" />
                            <SelectInput id="event-reminders" value={form.data.reminders} onChange={(e) => form.setData('reminders', e.target.value)} className="mt-1 block w-full">
                                {REMINDER_OPTIONS.map((o) => <option key={o.value} value={o.value}>{o.label}</option>)}
                            </SelectInput>
                        </div>
                        <div>
                            <InputLabel htmlFor="event-description" value="Notes" />
                            <TextArea id="event-description" rows={3} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} placeholder="What it's about, what to bring" className="mt-1 block w-full" />
                        </div>
                        <div className="flex justify-end gap-3 pt-5 border-t border-white/10">
                            <Button variant="secondary" onClick={closeForm} type="button">Cancel</Button>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? 'Saving...' : editing === 'new' ? 'Schedule' : 'Save Changes'}
                            </Button>
                        </div>
                    </form>
                </div>
            </Modal>
        </AuthenticatedLayout>
    );
}

function EventDetails({ event, onRespond, responding, onEdit, onCancel }) {
    return (
        <div>
            <p className="text-xs font-medium text-red-300">
                <i aria-hidden="true" className={`fas ${KIND_ICONS[event.kind] || 'fa-calendar'} mr-1.5`} />
                {KIND_LABELS[event.kind] || 'Event'}{event.project_name ? ` · ${event.project_name}` : ''}
            </p>
            <p className="mt-1 font-medium text-white">{event.title}</p>
            <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-400">
                <span><i aria-hidden="true" className="fas fa-clock mr-1.5" />{event.all_day ? 'All day' : `${event.start_time}${event.end_time ? `–${event.end_time}` : ''}`}</span>
                {event.location && <span><i aria-hidden="true" className="fas fa-location-dot mr-1.5" />{event.location}</span>}
                {event.organizer_name && <span><i aria-hidden="true" className="fas fa-user mr-1.5" />{event.organizer_name}</span>}
            </div>
            {event.description && <p className="mt-2 whitespace-pre-line text-sm text-gray-300">{event.description}</p>}
            {event.attendees.length > 0 && (
                <ul className="mt-3 flex flex-wrap gap-1.5" aria-label="Who's invited">
                    {event.attendees.map((a) => (
                        <li key={a.id} className={`rounded-full px-2.5 py-0.5 text-xs ${a.response === 'accepted' ? 'bg-green-500/10 text-green-400' : a.response === 'declined' ? 'bg-red-500/10 text-red-400 line-through' : 'bg-white/5 text-gray-400'}`}>
                            {a.name}{a.response === 'tentative' ? ' (maybe)' : ''}
                        </li>
                    ))}
                </ul>
            )}
            <div className="mt-4 flex flex-wrap items-center gap-2">
                {event.my_response && RESPONSES.map((r) => (
                    <button
                        key={r.value}
                        type="button"
                        onClick={() => onRespond(r.value)}
                        disabled={responding}
                        aria-pressed={event.my_response === r.value}
                        className={`rounded-lg px-3 py-1.5 text-xs font-medium transition ${event.my_response === r.value ? 'bg-white/15 text-white' : 'text-gray-400 hover:bg-white/10 hover:text-white'}`}
                    >
                        <i aria-hidden="true" className={`fas ${r.icon} mr-1`} />{r.label}
                    </button>
                ))}
                <a href={route('events.ics', event.id)} className="rounded-lg px-3 py-1.5 text-xs font-medium text-gray-400 transition hover:bg-white/10 hover:text-white">
                    <i aria-hidden="true" className="fas fa-calendar-plus mr-1" />Add to my calendar
                </a>
                {event.can_update && (
                    <>
                        <button type="button" onClick={onEdit} className="rounded-lg px-3 py-1.5 text-xs font-medium text-gray-400 transition hover:bg-white/10 hover:text-white">
                            <i aria-hidden="true" className="fas fa-pen mr-1" />Change
                        </button>
                        <button type="button" onClick={onCancel} className="rounded-lg px-3 py-1.5 text-xs font-medium text-gray-400 transition hover:bg-red-500/10 hover:text-red-400">
                            <i aria-hidden="true" className="fas fa-trash mr-1" />Cancel it
                        </button>
                    </>
                )}
            </div>
        </div>
    );
}
