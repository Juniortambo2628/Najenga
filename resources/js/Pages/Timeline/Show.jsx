import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Link, router, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import DetailPage, { DetailText } from '@/Components/DetailPage';
import StatusBadge, { formatStatus } from '@/Components/StatusBadge';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';
import TextArea from '@/Components/TextArea';
import useAction, { visit } from '@/Hooks/useAction';
import formatDate, { shortDate, yearOf } from '@/Utils/formatDate';
import { formatCurrency } from '@/Config/currencies';

const DAY = 24 * 60 * 60 * 1000;

/** How long a milestone runs, in days (to today while it has no end). */
export function milestoneDays(start, end, today = new Date()) {
    if (!start) return null;
    const days = Math.round((new Date(end || today) - new Date(start)) / DAY) + 1;
    return days > 0 ? days : null;
}

/** How each checkpoint state shows: its icon, colour and words. */
export const CHECKPOINT_STATES = {
    pending: { icon: 'fa-circle', tone: 'text-white/30', label: 'To do' },
    done: { icon: 'fa-check', tone: 'text-amber-300', label: 'Done, waiting for sign-off' },
    signed_off: { icon: 'fa-check-double', tone: 'text-emerald-400', label: 'Signed off' },
};

/** A checkpoint's measurement in words: drawn, measured, and how far off; null when it has none. */
export function measurementLine(c) {
    if (c.expected_mm === null || c.expected_mm === undefined) return null;
    const drawn = `Drawn ${c.expected_mm} mm (within ${c.tolerance_mm} mm)`;
    if (c.measured_mm === null || c.measured_mm === undefined) return { text: `${drawn}, not measured yet`, off: false };
    const off = Math.abs(c.deviation_mm);
    return c.out_of_tolerance
        ? { text: `${drawn}, measured ${c.measured_mm} mm: ${off} mm off`, off: true }
        : { text: `${drawn}, measured ${c.measured_mm} mm${off ? ` (${off} mm off, within)` : ''}`, off: false };
}

/** How Claude's check of a photo shows. */
export const PHOTO_VERDICTS = {
    looks_right: { icon: 'fa-circle-check', tone: 'text-emerald-300', label: 'The photo looks right' },
    doubt: { icon: 'fa-triangle-exclamation', tone: 'text-amber-300', label: 'Something in the photo may not match' },
    cannot_tell: { icon: 'fa-circle-question', tone: 'text-white/60', label: "Can't tell from the photo" },
};

/** Mark a checkpoint done: a photo of the project as evidence (required where it asks for one), and a note. */
function CompleteModal({ checkpoint, photos, onClose }) {
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({ photo_id: '', note: '', measured_mm: '' });
    const close = () => {
        onClose();
        reset();
        clearErrors();
    };

    const submit = (e) => {
        e.preventDefault();
        post(route('checkpoints.complete', checkpoint.id), { preserveScroll: true, onSuccess: close });
    };

    return (
        <Modal show={checkpoint !== null} onClose={close} maxWidth="lg">
            {checkpoint && (
                <div className="p-8">
                    <h2 className="text-xl font-bold text-white mb-6">Mark done: {checkpoint.title}</h2>
                    <form onSubmit={submit} className="space-y-5">
                        <fieldset>
                            <legend id="checkpoint-photo-label" className="block text-sm font-medium text-gray-300 mb-1.5">
                                Photo {checkpoint.requires_photo ? '(needed)' : '(optional)'}
                            </legend>
                            {photos.length === 0 ? (
                                <p className="mt-2 text-sm text-white/50">
                                    This project has no photos yet. <Link href={route('photos.create')} className="text-[#DC143C] hover:text-white">Upload one</Link>, then come back.
                                </p>
                            ) : (
                                <div className="mt-2 grid max-h-72 grid-cols-4 gap-2 overflow-y-auto sm:grid-cols-5" role="radiogroup" aria-labelledby="checkpoint-photo-label" aria-describedby={errors.photo_id ? 'checkpoint-photo-error' : undefined}>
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
                            <InputError id="checkpoint-photo-error" message={errors.photo_id} className="mt-1" />
                        </fieldset>
                        {checkpoint.expected_mm !== null && checkpoint.expected_mm !== undefined && (
                            <div>
                                <InputLabel htmlFor="checkpoint-measured" value="Measured (mm)" />
                                <TextInput
                                    id="checkpoint-measured"
                                    type="number"
                                    min="0"
                                    step="1"
                                    value={data.measured_mm}
                                    onChange={(e) => setData('measured_mm', e.target.value)}
                                    aria-invalid={!!errors.measured_mm}
                                    aria-describedby={errors.measured_mm ? 'checkpoint-measured-error' : 'checkpoint-measured-hint'}
                                    className="mt-1 block w-full"
                                />
                                <p id="checkpoint-measured-hint" className="text-xs text-gray-400 mt-1">Drawn {checkpoint.expected_mm} mm, within {checkpoint.tolerance_mm} mm.</p>
                                <InputError id="checkpoint-measured-error" message={errors.measured_mm} className="mt-1" />
                            </div>
                        )}
                        <div>
                            <InputLabel htmlFor="checkpoint-note" value="Note" />
                            <TextArea
                                id="checkpoint-note"
                                aria-invalid={!!errors.note}
                                aria-describedby={errors.note ? 'checkpoint-note-error' : undefined}
                                value={data.note}
                                onChange={(e) => setData('note', e.target.value)}
                                rows={2}
                                placeholder="Anything worth knowing about it"
                                className="mt-1 block w-full"
                            />
                            <InputError id="checkpoint-note-error" message={errors.note} className="mt-1" />
                        </div>
                        <div className="flex justify-end gap-3 pt-5 border-t border-white/10">
                            <Button variant="secondary" onClick={close} type="button">Cancel</Button>
                            <Button type="submit" disabled={processing}>
                                {processing ? 'Saving...' : 'Mark Done'}
                            </Button>
                        </div>
                    </form>
                </div>
            )}
        </Modal>
    );
}

/** A checkpoint: its state, its evidence, and what you may do with it. */
function Checkpoint({ checkpoint, can, onComplete, act }) {
    const state = CHECKPOINT_STATES[checkpoint.state] ?? CHECKPOINT_STATES.pending;
    const measurement = measurementLine(checkpoint);
    const check = checkpoint.photo_check ?? {};
    const verdict = PHOTO_VERDICTS[check.verdict];
    const iconButton = 'p-2 text-gray-400 hover:text-white hover:bg-white/10 rounded-lg transition';

    return (
        <li className="flex gap-3 rounded-xl bg-white/5 p-3">
            <i aria-hidden="true" className={`fas ${state.icon} mt-1 w-4 text-center text-sm ${state.tone}`} />
            <div className="flex min-w-0 flex-1 flex-col gap-2 sm:flex-row sm:items-start">
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-sm font-medium text-white">{checkpoint.title}</span>
                        {checkpoint.requires_photo && (
                            <span className="rounded-full bg-white/10 px-2 py-0.5 text-[11px] text-white/60">
                                <i aria-hidden="true" className="fas fa-camera mr-1" />Needs a photo
                            </span>
                        )}
                    </div>
                    <p className={`mt-0.5 text-xs ${state.tone}`}>
                        {state.label}
                        {checkpoint.state === 'done' && checkpoint.done_by && ` · marked by ${checkpoint.done_by}, ${shortDate(checkpoint.done_at)}`}
                        {checkpoint.state === 'signed_off' && checkpoint.signed_off_by && ` by ${checkpoint.signed_off_by}, ${shortDate(checkpoint.signed_off_at)}`}
                    </p>
                    {measurement && (
                        <p className={`mt-1 text-xs ${measurement.off ? 'font-semibold text-rose-300' : 'text-white/60'}`}>
                            <i aria-hidden="true" className={`fas ${measurement.off ? 'fa-ruler-combined' : 'fa-ruler'} mr-1.5`} />{measurement.text}
                        </p>
                    )}
                    {checkpoint.note && <p className="mt-1 whitespace-pre-wrap text-sm text-gray-300">{checkpoint.note}</p>}
                    {checkpoint.photo && (
                        <Link href={route('photos.show', checkpoint.photo.id)} className="mt-2 inline-block h-16 w-16 overflow-hidden rounded-lg bg-white/5">
                            {checkpoint.photo.thumb_url && <img loading="lazy" decoding="async" src={checkpoint.photo.thumb_url} alt={checkpoint.photo.title || 'Evidence photo'} className="h-full w-full object-cover" />}
                        </Link>
                    )}
                    {checkpoint.photo && check.status === 'checking' && (
                        <p role="status" className="mt-2 rounded-xl border border-white/10 bg-white/5 p-3 text-sm text-white/70"><i aria-hidden="true" className="fas fa-spinner fa-spin mr-2" />Claude is looking at the photo. What it sees appears here, usually within a minute.</p>
                    )}
                    {checkpoint.photo && check.status === 'checked' && verdict && (
                        <div className="mt-2 rounded-xl border border-white/10 bg-black/20 p-3">
                            <p className={`text-xs font-semibold ${verdict.tone}`}><i aria-hidden="true" className={`fas ${verdict.icon} mr-1.5`} />{verdict.label}</p>
                            <p className="mt-0.5 text-xs text-gray-300">{check.note}</p>
                            <p className="mt-1 text-[11px] text-white/45">Checked by Claude from the photo. A person still signs off.</p>
                        </div>
                    )}
                    {checkpoint.photo && check.status === 'failed' && check.note && (
                        <p role="alert" className="mt-2 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-200">{check.note}</p>
                    )}
                    {checkpoint.photo && can.check_photo && (can.update || can.sign_off) && check.status !== 'checking' && (
                        <button type="button" onClick={() => act.checkPhoto.run(checkpoint)} disabled={act.checkPhoto.isPending(checkpoint.id)} className="mt-2 block text-sm text-[#DC143C] hover:text-white">
                            <i aria-hidden="true" className="fas fa-wand-magic-sparkles mr-1.5" />{act.checkPhoto.isPending(checkpoint.id) ? 'Checking...' : check.status === 'checked' ? 'Check the photo again' : 'Check the photo with Claude'}
                        </button>
                    )}
                </div>
                <div className="flex shrink-0 items-start gap-1">
                    {can.sign_off && checkpoint.state === 'done' && (
                        <Button type="button" onClick={() => act.signOff.run(checkpoint)} disabled={act.signOff.isPending(checkpoint.id)}>
                            Sign Off
                        </Button>
                    )}
                    {can.update && checkpoint.state === 'pending' && (
                        <Button type="button" variant="secondary" onClick={() => onComplete(checkpoint)}>
                            Mark Done
                        </Button>
                    )}
                    {can.update && checkpoint.state !== 'pending' && (
                        <button type="button" onClick={() => act.reopen.run(checkpoint)} className={iconButton} title="Reopen" aria-label={`Reopen ${checkpoint.title}`}>
                            <i aria-hidden="true" className="fas fa-rotate-left text-sm" />
                        </button>
                    )}
                    {can.update && (
                        <button type="button" onClick={() => act.remove.run(checkpoint)} className="p-2 text-gray-400 hover:text-red-400 hover:bg-red-500/10 rounded-lg transition" title="Remove" aria-label={`Remove ${checkpoint.title}`}>
                            <i aria-hidden="true" className="fas fa-trash text-sm" />
                        </button>
                    )}
                </div>
            </div>
        </li>
    );
}

/**
 * The milestone's stage payment: released (and the expense it became), ready
 * for the client to release, or what it waits on.
 */
function StagePayment({ payment, currency, canRelease, onRelease, releasing }) {
    const released = !!payment.released_at;
    const ready = !released && !payment.blocker;
    return (
        <div className={`mb-4 flex flex-col gap-3 rounded-xl border p-4 sm:flex-row sm:items-center ${released ? 'border-emerald-500/30 bg-emerald-500/10' : 'border-white/10 bg-white/5'}`}>
            <i aria-hidden="true" className={`fas fa-money-bill-wave ${released ? 'text-emerald-400' : 'text-rose-300'}`} />
            <div className="min-w-0 flex-1">
                <p className="text-sm font-semibold text-white">Stage payment: {formatCurrency(payment.amount, currency)}</p>
                <p className="mt-0.5 text-xs text-white/60">
                    {released
                        ? `Released${payment.released_by ? ` by ${payment.released_by}` : ''}, ${shortDate(payment.released_at)}.`
                        : ready
                          ? canRelease
                              ? 'Every checkpoint is signed off: you can release it.'
                              : 'Every checkpoint is signed off: waiting for the client to release it.'
                          : payment.blocker}
                </p>
            </div>
            {released && payment.expense_id && (
                <Link href={route('expenses.show', payment.expense_id)} className="text-sm text-[#DC143C] hover:text-white">
                    See the expense
                </Link>
            )}
            {ready && canRelease && (
                <Button type="button" onClick={onRelease} disabled={releasing}>
                    Release Payment
                </Button>
            )}
        </div>
    );
}

/** Add a checkpoint: what must be true, and whether a photo must show it. */
function AddCheckpoint({ timelineId }) {
    const { data, setData, post, processing, errors, reset } = useForm({ title: '', requires_photo: false, expected_mm: '', tolerance_mm: '' });

    const submit = (e) => {
        e.preventDefault();
        post(route('checkpoints.store', timelineId), { preserveScroll: true, onSuccess: () => reset() });
    };

    return (
        <form onSubmit={submit} className="mt-4 space-y-3 border-t border-white/10 pt-4">
            <div>
                <InputLabel htmlFor="checkpoint-title" value="Add a checkpoint" />
                <TextInput
                    id="checkpoint-title"
                    aria-invalid={!!errors.title}
                    aria-describedby={errors.title ? 'checkpoint-title-error' : undefined}
                    value={data.title}
                    onChange={(e) => setData('title', e.target.value)}
                    placeholder="Waste pipe from the corner"
                    className="mt-1 block w-full"
                />
                <InputError id="checkpoint-title-error" message={errors.title} className="mt-1" />
            </div>
            <div className="flex flex-wrap items-start gap-3">
                <div className="w-36">
                    <InputLabel htmlFor="checkpoint-expected" value="Drawn (mm)" />
                    <TextInput id="checkpoint-expected" type="number" min="0" step="1" value={data.expected_mm} onChange={(e) => setData('expected_mm', e.target.value)} placeholder="Optional" aria-invalid={!!errors.expected_mm} aria-describedby={errors.expected_mm ? 'checkpoint-expected-error' : undefined} className="mt-1 block w-full" />
                    <InputError id="checkpoint-expected-error" message={errors.expected_mm} className="mt-1" />
                </div>
                <div className="w-36">
                    <InputLabel htmlFor="checkpoint-tolerance" value="Within (mm)" />
                    <TextInput id="checkpoint-tolerance" type="number" min="0" step="1" value={data.tolerance_mm} onChange={(e) => setData('tolerance_mm', e.target.value)} placeholder="10" disabled={data.expected_mm === ''} aria-invalid={!!errors.tolerance_mm} aria-describedby={errors.tolerance_mm ? 'checkpoint-tolerance-error' : 'checkpoint-tolerance-hint'} className="mt-1 block w-full" />
                    <p id="checkpoint-tolerance-hint" className="text-xs text-gray-400 mt-1">10 mm unless set</p>
                    <InputError id="checkpoint-tolerance-error" message={errors.tolerance_mm} className="mt-1" />
                </div>
                <label className="mt-8 flex items-center gap-2 text-sm text-gray-300">
                    <input
                        type="checkbox"
                        checked={data.requires_photo}
                        onChange={(e) => setData('requires_photo', e.target.checked)}
                        className="rounded border-gray-400 bg-white/5 text-[#DC143C] focus:ring-[#DC143C]"
                    />
                    Needs a photo
                </label>
                <Button type="submit" disabled={processing || !data.title.trim()} className="mt-6 ml-auto">
                    {processing ? 'Adding...' : 'Add'}
                </Button>
            </div>
        </form>
    );
}

/** One milestone: its dates and checkpoints as summary cards, its checkpoints in the main panel, the rest beside them. */
export default function Show({ timeline, checkpoints = [], photos = [], can = {} }) {
    const [completing, setCompleting] = useState(null);
    const days = milestoneDays(timeline.start_date, timeline.end_date);
    const status = timeline.status ? formatStatus(timeline.status) : '—';
    const signed = checkpoints.filter((c) => c.state === 'signed_off').length;
    const checking = checkpoints.some((c) => c.photo_check?.status === 'checking');

    // While Claude looks at a photo, look again every few seconds.
    useEffect(() => {
        if (!checking) return undefined;
        const timer = setInterval(() => router.reload({ only: ['checkpoints'] }), 4000);
        return () => clearInterval(timer);
    }, [checking]);

    const act = {
        signOff: useAction((c) => visit('post', route('checkpoints.sign-off', c.id), c.out_of_tolerance ? { accept_deviation: true } : {}), {
            confirm: (c) => (c.out_of_tolerance
                ? { title: `Accept "${c.title}" as built?`, message: `It was measured ${Math.abs(c.deviation_mm)} mm off the drawn measurement, outside the ${c.tolerance_mm} mm it should be within. Signing off accepts it as it is.`, confirmLabel: 'Accept and sign off' }
                : { title: `Sign off "${c.title}"?`, message: 'You confirm this checkpoint is done as agreed.', confirmLabel: 'Sign off' }),
            key: (c) => c.id,
        }),
        checkPhoto: useAction((c) => visit('post', route('checkpoints.check-photo', c.id)), { key: (c) => c.id }),
        reopen: useAction((c) => visit('post', route('checkpoints.reopen', c.id)), {
            confirm: (c) => ({ title: `Reopen "${c.title}"?`, message: c.state === 'signed_off' ? 'Its sign-off is withdrawn too.' : 'It goes back to to do.', confirmLabel: 'Reopen' }),
            key: (c) => c.id,
        }),
        release: useAction(() => visit('post', route('timelines.release-payment', timeline.id)), {
            confirm: () => ({
                title: 'Release the stage payment?',
                message: `${formatCurrency(timeline.payment?.amount, timeline.currency)} is recorded as an expense of this project${timeline.zone ? ` in ${timeline.zone.name}` : ''}.`,
                confirmLabel: 'Release payment',
            }),
            key: () => 'release',
        }),
        remove: useAction((c) => visit('delete', route('checkpoints.destroy', c.id)), {
            confirm: 'Remove this checkpoint?',
            key: (c) => c.id,
        }),
    };

    return (
        <AuthenticatedLayout>
            <DetailPage
                title={timeline.title}
                subtitle={[timeline.project?.name, timeline.zone?.name].filter(Boolean).join(' · ') || 'Milestone'}
                parent={{ label: 'Timeline', href: route('timeline') }}
                badges={timeline.status && <StatusBadge status={timeline.status} />}
                summary={[
                    { label: 'Checkpoints', value: checkpoints.length ? `${signed}/${checkpoints.length}` : '—', icon: 'fa-clipboard-check', hint: checkpoints.length ? 'Signed off' : 'None yet' },
                    { label: 'Starts', value: shortDate(timeline.start_date) || '—', icon: 'fa-play', hint: yearOf(timeline.start_date) || undefined },
                    { label: 'Ends', value: shortDate(timeline.end_date) || 'Ongoing', icon: 'fa-flag-checkered', hint: yearOf(timeline.end_date) || undefined },
                    { label: 'Length', value: days ? `${days} day${days === 1 ? '' : 's'}` : '—', icon: 'fa-hourglass-half', hint: timeline.end_date ? undefined : 'So far' },
                ]}
                main={{ title: 'Checkpoints', icon: 'fa-clipboard-check' }}
                details={{
                    title: 'Milestone',
                    icon: 'fa-timeline',
                    rows: [
                        { label: 'Project', value: timeline.project?.name },
                        timeline.zone && { label: 'Zone', value: timeline.zone.name },
                        { label: 'Status', value: status },
                        { label: 'Start date', value: formatDate(timeline.start_date) },
                        { label: 'End date', value: formatDate(timeline.end_date) || 'Ongoing' },
                    ],
                    content: <DetailText title="Description">{timeline.description}</DetailText>,
                }}
                actions={[
                    can.update && { id: 'edit', label: 'Edit Milestone', icon: 'fa-pen', href: route('timeline.edit', timeline.id), variant: 'primary' },
                    timeline.zone && { id: 'zone', label: 'Open Zone', icon: 'fa-border-all', href: route('zones.show', timeline.zone.id) },
                    timeline.project_id && { id: 'project', label: 'Open Project', icon: 'fa-folder', href: route('projects.show', timeline.project_id) },
                ].filter(Boolean)}
            >
                {timeline.payment && (
                    <StagePayment
                        payment={timeline.payment}
                        currency={timeline.currency}
                        canRelease={can.sign_off}
                        onRelease={() => act.release.run()}
                        releasing={act.release.pending}
                    />
                )}
                {checkpoints.length === 0 ? (
                    <p className="text-sm text-white/50">
                        No checkpoints yet. A checkpoint is what must be true before this milestone counts as done; the project&apos;s client signs each one off.
                    </p>
                ) : (
                    <ul className="space-y-2">
                        {checkpoints.map((checkpoint) => (
                            <Checkpoint key={checkpoint.id} checkpoint={checkpoint} can={can} onComplete={setCompleting} act={act} />
                        ))}
                    </ul>
                )}
                {can.update && <AddCheckpoint timelineId={timeline.id} />}
            </DetailPage>

            <CompleteModal checkpoint={completing} photos={photos} onClose={() => setCompleting(null)} />
        </AuthenticatedLayout>
    );
}
