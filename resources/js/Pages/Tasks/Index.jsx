import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import DashboardPage from '@/Components/DashboardPage';
import EmptyState from '@/Components/EmptyState';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';
import SelectInput from '@/Components/SelectInput';
import ZoneSelect from '@/Components/ZoneSelect';
import TextArea from '@/Components/TextArea';
import CommentsSection from '@/Components/CommentsSection';
import useAction, { visit } from '@/Hooks/useAction';
import useMultiSelect from '@/Hooks/useMultiSelect';
import useBulkDelete from '@/Hooks/useBulkDelete';
import useActiveProjectId from '@/Hooks/useActiveProjectId';
import useVisibleActions, { editableProjects } from '@/Hooks/useVisibleActions';
import { rootBreadcrumbs } from '@/Config/navigation';
import formatDate from '@/Utils/formatDate';

const GROUPS = [
    { id: 'open', label: 'Everything open', icon: 'fa-list-check' },
    { id: 'overdue', label: 'Overdue', icon: 'fa-triangle-exclamation', group: 'When' },
    { id: 'today', label: 'Today', icon: 'fa-sun', group: 'When' },
    { id: 'upcoming', label: 'Coming up', icon: 'fa-calendar-days', group: 'When' },
    { id: 'undated', label: 'No date', icon: 'fa-inbox', group: 'When' },
    { id: 'mine', label: 'Given to me', icon: 'fa-user', group: 'Who' },
    { id: 'suggested', label: 'Suggested', icon: 'fa-wand-magic-sparkles', group: 'Found in uploads' },
    { id: 'done', label: 'Done', icon: 'fa-circle-check', group: 'Finished' },
];

const EMPTY = {
    open: { icon: 'fa-list-check', title: 'Nothing to do yet', message: 'Add the first to-do for this project, or upload a quotation or ticket and Najenga will suggest some.' },
    overdue: { icon: 'fa-circle-check', title: 'Nothing overdue', message: 'Everything with a date is on time.' },
    today: { icon: 'fa-sun', title: 'Nothing due today', message: 'Enjoy the quiet.' },
    upcoming: { icon: 'fa-calendar-days', title: 'Nothing coming up', message: 'To-dos with a date after today show here.' },
    undated: { icon: 'fa-inbox', title: 'Nothing without a date', message: 'Every open to-do has a day.' },
    mine: { icon: 'fa-user', title: 'Nothing given to you', message: 'To-dos someone gives you show here.' },
    suggested: { icon: 'fa-wand-magic-sparkles', title: 'No suggestions', message: 'Upload a flight ticket, a quotation, an invoice or a letter and the to-dos in it are suggested here.' },
    done: { icon: 'fa-circle-check', title: 'Nothing ticked off yet', message: 'Finished to-dos show here.' },
};

const PRIORITY_STYLES = {
    high: 'bg-red-500/10 text-red-400',
    low: 'bg-gray-500/10 text-gray-400',
};

const KIND_ICONS = { flight: 'fa-plane-departure', meeting: 'fa-people-group', quote: 'fa-file-signature', invoice: 'fa-file-invoice-dollar', deadline: 'fa-hourglass-half' };

const blankForm = (projectId = '') => ({ project_id: projectId, zone_id: '', title: '', notes: '', due_on: '', due_time: '', priority: 'normal', assignee_id: '' });

/** "Today", "Tomorrow", "Yesterday", else the date. */
function dueLabel(date, today) {
    if (!date) return null;
    const days = Math.round((new Date(`${date}T00:00:00`) - new Date(`${today}T00:00:00`)) / 86400000);
    if (days === 0) return 'Today';
    if (days === 1) return 'Tomorrow';
    if (days === -1) return 'Yesterday';
    return formatDate(date);
}

function groupOf(task, today) {
    if (task.status === 'done') return 'done';
    if (!task.due_on) return 'undated';
    if (task.due_on < today) return 'overdue';
    if (task.due_on === today) return 'today';
    return 'upcoming';
}

function TaskRow({ task, today, onToggle, onOpen, onEdit, onDelete, toggling, isSelected, onSelect, selectable }) {
    const done = task.status === 'done';
    const late = !done && task.due_on && task.due_on < today;

    return (
        <li className={`flex items-start gap-3 bg-surface-panel/90 border border-white/[0.08] rounded-2xl p-4 hover:border-white/20 transition ${isSelected ? 'opacity-75' : ''}`}>
            {selectable && (
                <input
                    type="checkbox"
                    checked={isSelected}
                    onChange={() => onSelect(task.id)}
                    aria-label={`Select ${task.title}`}
                    className="mt-1 rounded border-gray-400 bg-white/5 text-[#DC143C] focus:ring-[#DC143C]"
                />
            )}
            <button
                type="button"
                onClick={() => onToggle(task)}
                disabled={!task.can.complete || toggling}
                aria-pressed={done}
                aria-label={done ? `Open "${task.title}" again` : `Tick off "${task.title}"`}
                className={`mt-0.5 flex h-6 w-6 flex-shrink-0 items-center justify-center rounded-full border transition focus:outline-none focus:ring-2 focus:ring-[#DC143C] disabled:cursor-default ${
                    done ? 'border-green-500 bg-green-500/20 text-green-400' : 'border-white/30 text-transparent hover:border-white/60 hover:text-white/40'
                }`}
            >
                <i aria-hidden="true" className="fas fa-check text-[11px]" />
            </button>

            <div className="min-w-0 flex-1">
                <button type="button" onClick={() => onOpen(task)} className={`text-left font-medium hover:text-red-400 transition ${done ? 'text-gray-400 line-through' : 'text-white'}`}>
                    {task.title}
                </button>
                <div className="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-400">
                    {task.due_on && (
                        <span className={late ? 'text-red-400' : undefined}>
                            <i aria-hidden="true" className="fas fa-calendar mr-1.5" />
                            {dueLabel(task.due_on, today)}{task.due_time ? ` · ${task.due_time}` : ''}
                        </span>
                    )}
                    {task.assignee_name && <span><i aria-hidden="true" className="fas fa-user mr-1.5" />{task.assignee_name}</span>}
                    {task.zone_name && <span><i aria-hidden="true" className="fas fa-border-all mr-1.5" />{task.zone_name}</span>}
                    {task.project_name && <span><i aria-hidden="true" className="fas fa-project-diagram mr-1.5" />{task.project_name}</span>}
                    {task.comments_count > 0 && <span><i aria-hidden="true" className="fas fa-comment mr-1.5" />{task.comments_count}</span>}
                    {task.source === 'plan' && <span className="text-xs"><i aria-hidden="true" className="fas fa-map-pin mr-1.5" />Pinned on a floor plan</span>}
                    {task.source !== 'manual' && task.source !== 'plan' && <span className="text-xs"><i aria-hidden="true" className="fas fa-wand-magic-sparkles mr-1.5" />Found in an upload</span>}
                    {PRIORITY_STYLES[task.priority] && (
                        <span className={`rounded-full px-2 py-0.5 text-xs font-medium capitalize ${PRIORITY_STYLES[task.priority]}`}>{task.priority}</span>
                    )}
                    {done && task.completer_name && <span className="text-xs">Done by {task.completer_name}</span>}
                </div>
            </div>

            {task.can.update && (
                <div className="flex items-center gap-1">
                    <button type="button" onClick={() => onEdit(task)} className="p-2 text-gray-400 hover:text-white hover:bg-white/10 rounded-lg transition" aria-label={`Edit "${task.title}"`}>
                        <i aria-hidden="true" className="fas fa-pen text-sm" />
                    </button>
                    <button type="button" onClick={() => onDelete(task)} className="p-2 text-gray-400 hover:text-red-400 hover:bg-red-500/10 rounded-lg transition" aria-label={`Delete "${task.title}"`}>
                        <i aria-hidden="true" className="fas fa-trash text-sm" />
                    </button>
                </div>
            )}
        </li>
    );
}

function SuggestionRow({ suggestion, today, projects, defaultProjectId, onAccept, onDismiss, busy }) {
    const [projectId, setProjectId] = useState(suggestion.project_id || defaultProjectId || '');
    const needsProject = !suggestion.project_id;

    return (
        <li className="flex flex-col gap-3 bg-surface-panel/90 border border-amber-400/20 rounded-2xl p-4 sm:flex-row sm:items-start">
            <span aria-hidden="true" className="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-full bg-amber-400/10 text-amber-300">
                <i className={`fas ${KIND_ICONS[suggestion.kind] || 'fa-wand-magic-sparkles'} text-sm`} />
            </span>
            <div className="min-w-0 flex-1">
                <p className="font-medium text-white">{suggestion.title}</p>
                <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-400">
                    {suggestion.due_on && (
                        <span><i aria-hidden="true" className="fas fa-calendar mr-1.5" />{dueLabel(suggestion.due_on, today)}{suggestion.due_time ? ` · ${suggestion.due_time.slice(0, 5)}` : ''}</span>
                    )}
                    {suggestion.source_label && <span><i aria-hidden="true" className="fas fa-paperclip mr-1.5" />{suggestion.source_label}</span>}
                    {suggestion.project?.name && <span><i aria-hidden="true" className="fas fa-project-diagram mr-1.5" />{suggestion.project.name}</span>}
                </div>
                {suggestion.notes && <p className="mt-2 whitespace-pre-line text-xs text-gray-400">{suggestion.notes}</p>}
                {needsProject && (
                    <div className="mt-3 max-w-xs">
                        <InputLabel htmlFor={`suggestion-project-${suggestion.id}`} value="Project" />
                        <SelectInput id={`suggestion-project-${suggestion.id}`} value={projectId} onChange={(e) => setProjectId(e.target.value)} className="block w-full">
                            <option value="">Choose a project</option>
                            {projects.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                        </SelectInput>
                    </div>
                )}
            </div>
            <div className="flex gap-2 sm:flex-col">
                <Button type="button" disabled={busy || (needsProject && !projectId)} onClick={() => onAccept(suggestion, projectId)}>
                    <i aria-hidden="true" className={`fas ${suggestion.as_event && suggestion.due_on ? 'fa-calendar-plus' : 'fa-plus'} mr-1.5`} />
                    {suggestion.as_event && suggestion.due_on ? 'Add to calendar' : 'Add to list'}
                </Button>
                <Button type="button" variant="secondary" disabled={busy} onClick={() => onDismiss(suggestion)}>Dismiss</Button>
            </div>
        </li>
    );
}

export default function TasksIndex({ tasks = [], projects = [], members = {}, zones = [], suggestions = [], today, openTaskId = null }) {
    const [activeProjectId] = useActiveProjectId();
    const { canEdit, visible } = useVisibleActions();
    const [group, setGroup] = useState('open');
    const [search, setSearch] = useState('');
    const [editing, setEditing] = useState(null); // null, 'new', or a task
    const [viewing, setViewing] = useState(() => tasks.find((t) => t.id === openTaskId) || null);
    const { selected, toggle, selectAll, deselectAll, clear, isSelected, count: selectedCount } = useMultiSelect();
    const writable = editableProjects(projects);
    const defaultProjectId = writable.some((p) => String(p.id) === String(activeProjectId)) ? activeProjectId : (writable[0]?.id ?? '');

    const form = useForm(blankForm(defaultProjectId));

    // Keep the open to-do current after a reload (a comment, ticking it off).
    useEffect(() => {
        if (viewing) setViewing(tasks.find((t) => t.id === viewing.id) || null);
    }, [tasks]);

    const inProject = (item) => !activeProjectId || String(item.project_id) === String(activeProjectId);
    const scoped = useMemo(() => tasks.filter(inProject), [tasks, activeProjectId]);
    const scopedSuggestions = useMemo(() => suggestions.filter((s) => !s.project_id || inProject(s)), [suggestions, activeProjectId]);

    const counts = useMemo(() => {
        const c = { open: 0, overdue: 0, today: 0, upcoming: 0, undated: 0, mine: 0, done: 0, suggested: scopedSuggestions.length };
        scoped.forEach((t) => {
            const g = groupOf(t, today);
            c[g] += 1;
            if (g !== 'done') c.open += 1;
            if (g !== 'done' && t.assigned_to_me) c.mine += 1;
        });
        return c;
    }, [scoped, scopedSuggestions, today]);

    const shown = useMemo(() => {
        const q = search.trim().toLowerCase();
        return scoped.filter((t) => {
            const g = groupOf(t, today);
            const inGroup = group === 'open' ? g !== 'done' : group === 'mine' ? g !== 'done' && t.assigned_to_me : g === group;
            return inGroup && (!q || [t.title, t.notes, t.assignee_name, t.project_name].some((f) => f && f.toLowerCase().includes(q)));
        });
    }, [scoped, group, search, today]);

    const openNew = () => {
        form.clearErrors();
        form.setData(blankForm(defaultProjectId));
        setEditing('new');
    };
    const openEdit = (task) => {
        form.clearErrors();
        form.setData({
            project_id: task.project_id,
            title: task.title,
            notes: task.notes || '',
            due_on: task.due_on || '',
            due_time: task.due_time || '',
            priority: task.priority || 'normal',
            assignee_id: task.assignee_id || '',
            zone_id: task.zone_id || '',
        });
        setViewing(null);
        setEditing(task);
    };
    const closeForm = () => setEditing(null);

    const submit = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: closeForm };
        form.transform((data) => {
            const payload = { ...data, assignee_id: data.assignee_id || null, due_on: data.due_on || null, due_time: data.due_time || null };
            if (editing !== 'new') delete payload.project_id;
            return payload;
        });
        if (editing === 'new') form.post(route('tasks.store'), options);
        else form.patch(route('tasks.update', editing.id), options);
    };

    const toggleTask = useAction((task) => visit('post', route('tasks.toggle', task.id)), { key: (task) => task.id, error: "Couldn't change the to-do" });
    const deleteTask = useAction((task) => visit('delete', route('tasks.destroy', task.id)), {
        confirm: 'Delete this to-do?',
        key: (task) => task.id,
        onSuccess: () => setViewing(null),
    });
    const accept = useAction((suggestion, projectId) => visit('post', route('task-suggestions.accept', suggestion.id), { project_id: projectId || null }), {
        key: (suggestion) => suggestion.id,
        error: "Couldn't add the suggestion",
    });
    const dismiss = useAction((suggestion) => visit('post', route('task-suggestions.dismiss', suggestion.id)), { key: (suggestion) => suggestion.id });

    const handleBulkDelete = useBulkDelete({
        selected,
        noun: 'to-do',
        path: (id) => route('tasks.destroy', id),
        onDone: clear,
        reload: ['tasks'],
    });

    const assignees = members[form.data.project_id] || [];
    const selectable = group !== 'suggested' && shown.some((t) => t.can.update);

    return (
        <AuthenticatedLayout>
            <Head title="To-dos" />

            <DashboardPage
                hero={{
                    title: 'To-dos',
                    subtitle: `${counts.open} open${counts.overdue ? ` · ${counts.overdue} overdue` : ''}${counts.suggested ? ` · ${counts.suggested} suggested` : ''}`,
                    breadcrumbs: [...rootBreadcrumbs(), { label: 'To-dos' }],
                }}
                panel={{
                    id: 'tasks',
                    title: 'To-dos',
                    icon: 'fa-list-check',
                    subtitle: 'Shared with everyone on the project',
                    items: GROUPS.map((g) => ({ id: g.id, label: g.label, icon: g.icon, group: g.group, count: counts[g.id] })),
                    activeId: group,
                    onChange: (id) => {
                        setGroup(id);
                        clear();
                    },
                }}
                toolbar={{
                    search: { value: search, onChange: setSearch, placeholder: 'Search to-dos' },
                    actions: visible([{ id: 'add', label: 'Add To-do', icon: 'fa-plus', onClick: openNew, variant: 'primary' }]),
                    selection: selectable ? {
                        count: selectedCount,
                        total: shown.length,
                        onSelectAll: () => selectAll(shown.filter((t) => t.can.update).map((t) => t.id)),
                        onDeselectAll: deselectAll,
                        actions: visible([{ id: 'delete', label: 'Delete Selected', icon: 'fa-trash', variant: 'danger', onClick: handleBulkDelete }]),
                    } : undefined,
                }}
            >
                {/* Found in uploads (a ticket's flights, a quotation's last day): said on the list itself, not only under Suggested. */}
                {group !== 'suggested' && scopedSuggestions.length > 0 && (
                    <div className="panel mb-6 flex flex-wrap items-center gap-3 p-4">
                        <i aria-hidden="true" className="fas fa-wand-magic-sparkles text-amber-300" />
                        <p className="min-w-0 flex-1 text-sm text-white/70">
                            {scopedSuggestions.length === 1 ? '1 to-do was found in your uploads and is waiting to be added or dismissed.' : `${scopedSuggestions.length} to-dos were found in your uploads and are waiting to be added or dismissed.`}
                        </p>
                        <Button type="button" onClick={() => { setGroup('suggested'); clear(); }}>
                            Review Suggestions
                        </Button>
                    </div>
                )}
                {group === 'suggested' ? (
                    scopedSuggestions.length === 0 ? (
                        <EmptyState {...EMPTY.suggested} />
                    ) : (
                        <ul className="space-y-3">
                            {scopedSuggestions.map((s) => (
                                <SuggestionRow
                                    key={s.id}
                                    suggestion={s}
                                    today={today}
                                    projects={writable}
                                    defaultProjectId={defaultProjectId}
                                    onAccept={(suggestion, projectId) => accept.run(suggestion, projectId)}
                                    onDismiss={(suggestion) => dismiss.run(suggestion)}
                                    busy={accept.isPending(s.id) || dismiss.isPending(s.id)}
                                />
                            ))}
                        </ul>
                    )
                ) : shown.length === 0 ? (
                    <EmptyState
                        {...EMPTY[group]}
                        title={search ? 'No to-dos match your search' : EMPTY[group].title}
                        action={canEdit && group === 'open' && !search ? { label: 'Add To-do', onClick: openNew } : undefined}
                    />
                ) : (
                    <ul className="space-y-3">
                        {shown.map((task) => (
                            <TaskRow
                                key={task.id}
                                task={task}
                                today={today}
                                onToggle={(t) => toggleTask.run(t)}
                                onOpen={setViewing}
                                onEdit={openEdit}
                                onDelete={(t) => deleteTask.run(t)}
                                toggling={toggleTask.isPending(task.id)}
                                selectable={selectable && task.can.update}
                                isSelected={isSelected(task.id)}
                                onSelect={(id) => toggle(id, true)}
                            />
                        ))}
                    </ul>
                )}
            </DashboardPage>

            {/* Add or change a to-do */}
            <Modal
                sheet
                show={editing !== null}
                onClose={closeForm}
                maxWidth="md"
                title={editing === 'new' ? 'Add a to-do' : 'Edit to-do'}
                footer={(
                    <>
                        <Button variant="secondary" onClick={closeForm} type="button">Cancel</Button>
                        <Button type="submit" form="task-form" disabled={form.processing}>
                            {form.processing ? 'Saving...' : editing === 'new' ? 'Add To-do' : 'Save To-do'}
                        </Button>
                    </>
                )}
            >
                <form id="task-form" onSubmit={submit} className="space-y-5">
                    <div>
                        <InputLabel htmlFor="task-title" value="What needs doing?" />
                        <TextInput id="task-title" autoFocus value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} aria-invalid={!!form.errors.title} aria-describedby={form.errors.title ? 'task-title-error' : undefined} placeholder="Order 50 bags of cement" className="mt-1 block w-full" />
                        <InputError id="task-title-error" message={form.errors.title} className="mt-1" />
                    </div>
                    {editing === 'new' && (
                        <div>
                            <InputLabel htmlFor="task-project" value="Project" />
                            <SelectInput id="task-project" value={form.data.project_id} onChange={(e) => form.setData({ ...form.data, project_id: e.target.value, assignee_id: '', zone_id: '' })} aria-invalid={!!form.errors.project_id} aria-describedby={form.errors.project_id ? 'task-project-error' : undefined} className="mt-1 block w-full">
                                <option value="">Choose a project</option>
                                {writable.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                            </SelectInput>
                            <InputError id="task-project-error" message={form.errors.project_id} className="mt-1" />
                        </div>
                    )}
                    <div>
                        <InputLabel htmlFor="task-assignee" value="Who does it?" />
                        <SelectInput id="task-assignee" value={form.data.assignee_id} onChange={(e) => form.setData('assignee_id', e.target.value)} aria-invalid={!!form.errors.assignee_id} aria-describedby={form.errors.assignee_id ? 'task-assignee-error' : undefined} className="mt-1 block w-full">
                            <option value="">Nobody yet</option>
                            {assignees.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
                        </SelectInput>
                        <InputError id="task-assignee-error" message={form.errors.assignee_id} className="mt-1" />
                    </div>
                    <ZoneSelect
                        id="task-zone"
                        zones={zones}
                        projectId={form.data.project_id}
                        value={form.data.zone_id}
                        onChange={(value) => form.setData('zone_id', value)}
                        error={form.errors.zone_id}
                    />
                    <div className="grid grid-cols-2 gap-4">
                        <div>
                            <InputLabel htmlFor="task-due-on" value="Due" />
                            <TextInput id="task-due-on" type="date" value={form.data.due_on} onChange={(e) => form.setData('due_on', e.target.value)} aria-invalid={!!form.errors.due_on} aria-describedby={form.errors.due_on ? 'task-due-on-error' : undefined} className="mt-1 block w-full" />
                            <InputError id="task-due-on-error" message={form.errors.due_on} className="mt-1" />
                        </div>
                        <div>
                            <InputLabel htmlFor="task-due-time" value="At (optional)" />
                            <TextInput id="task-due-time" type="time" value={form.data.due_time} onChange={(e) => form.setData('due_time', e.target.value)} aria-invalid={!!form.errors.due_time} aria-describedby={form.errors.due_time ? 'task-due-time-error' : undefined} className="mt-1 block w-full" />
                            <InputError id="task-due-time-error" message={form.errors.due_time} className="mt-1" />
                        </div>
                    </div>
                    <div>
                        <InputLabel htmlFor="task-priority" value="Priority" />
                        <SelectInput id="task-priority" value={form.data.priority} onChange={(e) => form.setData('priority', e.target.value)} className="mt-1 block w-full">
                            <option value="low">Low</option>
                            <option value="normal">Normal</option>
                            <option value="high">High</option>
                        </SelectInput>
                    </div>
                    <div>
                        <InputLabel htmlFor="task-notes" value="Notes" />
                        <TextArea id="task-notes" rows={3} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} aria-invalid={!!form.errors.notes} aria-describedby={form.errors.notes ? 'task-notes-error' : undefined} placeholder="Anything that helps whoever does it" className="mt-1 block w-full" />
                        <InputError id="task-notes-error" message={form.errors.notes} className="mt-1" />
                    </div>
                </form>
            </Modal>

            {/* One to-do: its notes and the discussion */}
            <Modal show={viewing !== null} onClose={() => setViewing(null)} maxWidth="2xl">
                {viewing && (
                    <div className="p-8">
                        <p className="text-[11px] font-bold text-[#DC143C] mb-1.5">{viewing.project_name}</p>
                        <h2 className={`text-xl font-bold mb-3 pr-8 ${viewing.status === 'done' ? 'text-gray-400 line-through' : 'text-white'}`}>{viewing.title}</h2>
                        <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm text-gray-400 mb-4">
                            <span><i aria-hidden="true" className="fas fa-calendar mr-1.5" />{viewing.due_on ? `${dueLabel(viewing.due_on, today)}${viewing.due_time ? ` · ${viewing.due_time}` : ''}` : 'No date'}</span>
                            <span><i aria-hidden="true" className="fas fa-user mr-1.5" />{viewing.assignee_name || 'Nobody yet'}</span>
                            {viewing.creator_name && <span>Added by {viewing.creator_name}</span>}
                        </div>
                        {viewing.notes && <p className="whitespace-pre-line text-gray-300 mb-4">{viewing.notes}</p>}
                        <div className="flex flex-wrap gap-2 mb-6">
                            {viewing.can.complete && (
                                <Button type="button" onClick={() => toggleTask.run(viewing)} disabled={toggleTask.isPending(viewing.id)}>
                                    <i aria-hidden="true" className={`fas ${viewing.status === 'done' ? 'fa-rotate-left' : 'fa-check'} mr-1.5`} />
                                    {viewing.status === 'done' ? 'Open again' : 'Tick off'}
                                </Button>
                            )}
                            {viewing.can.update && <Button type="button" variant="secondary" onClick={() => openEdit(viewing)}>Edit</Button>}
                        </div>
                        <div className="border-t border-white/10 pt-5">
                            <CommentsSection type="task" id={viewing.id} projectId={viewing.project_id} />
                        </div>
                    </div>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}
