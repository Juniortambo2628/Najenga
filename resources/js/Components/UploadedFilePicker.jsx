import { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Link } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import formatDate from '@/Utils/formatDate';

const isPdf = (file) => file.mime_type === 'application/pdf';

const FILTERS = [
    { value: 'all', label: 'All' },
    { value: 'document', label: 'Documents' },
    { value: 'photo', label: 'Photos' },
];

/**
 * The project's PDFs and images already uploaded (its documents and photos),
 * to pick one: search, show documents or photos, then "Use This File".
 * `onPick` gets { kind: 'document'|'photo', id, title, mime_type, url, thumb_url }.
 * `pending` while the chosen file is being used. With `multiple`, several
 * can be ticked and `onPick` gets them as a list. Inside a dialog it is
 * UploadedFilePicker; inside a page or a dialog's tab, on its own.
 */
export function UploadedFileList({ projectId, imagesOnly = false, multiple = false, onPick, onCancel, active = true, pending = false }) {
    const [files, setFiles] = useState(null);
    const [failed, setFailed] = useState(false);
    const [filter, setFilter] = useState('all');
    const [search, setSearch] = useState('');
    const [chosen, setChosen] = useState(null);
    const [ticked, setTicked] = useState([]);
    const isTicked = (file) => ticked.some((t) => t.kind === file.kind && t.id === file.id);
    const toggle = (file) => setTicked((list) => (isTicked(file) ? list.filter((t) => !(t.kind === file.kind && t.id === file.id)) : [...list, file]));
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        if (!active || !projectId) return undefined;
        let live = true;
        setFiles(null);
        setFailed(false);
        setChosen(null);
        setTicked([]);
        axios.get(route('projects.uploaded-files', projectId))
            .then((res) => live && setFiles(res.data.files || []))
            .catch(() => live && setFailed(true));
        return () => {
            live = false;
        };
    }, [active, projectId, attempt]);

    const shown = useMemo(() => (files || [])
        .filter((f) => !imagesOnly || !isPdf(f))
        .filter((f) => filter === 'all' || f.kind === filter)
        .filter((f) => !search.trim() || (f.title || '').toLowerCase().includes(search.trim().toLowerCase())), [files, filter, search, imagesOnly]);

    return (
        <div className="space-y-5">
            <div className="flex flex-wrap items-end gap-3">
                <div className="min-w-[12rem] flex-1">
                    <InputLabel htmlFor="uploaded-file-search" value="Search" />
                    <TextInput id="uploaded-file-search" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Name of the file" isFocused className="mt-1 block w-full" />
                </div>
                <div role="radiogroup" aria-label="Show" className="grid grid-cols-3 gap-1 rounded-xl border border-white/10 bg-white/5 p-1 text-sm">
                    {FILTERS.map((f) => (
                        <button
                            key={f.value}
                            type="button"
                            role="radio"
                            aria-checked={filter === f.value}
                            onClick={() => setFilter(f.value)}
                            className={`rounded-lg px-3 py-1.5 font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60 ${filter === f.value ? 'bg-gradient-to-r from-[rgb(139,0,0)] to-[rgb(220,20,60)] text-white' : 'text-gray-400 hover:text-white'}`}
                        >
                            {f.label}
                        </button>
                    ))}
                </div>
            </div>

            {failed ? (
                <div role="alert" className="space-y-2 py-10 text-center">
                    <p className="text-sm text-gray-400">Couldn&apos;t load the project&apos;s files.</p>
                    <button type="button" onClick={() => setAttempt((n) => n + 1)} className="text-sm text-[#DC143C] hover:text-white">Try again</button>
                </div>
            ) : files === null ? (
                <p role="status" className="rounded-xl border border-white/10 bg-white/5 p-3 text-sm text-white/70"><i aria-hidden="true" className="fas fa-spinner fa-spin mr-2" />Loading the project&apos;s files…</p>
            ) : shown.length === 0 ? (
                <p className="py-10 text-center text-sm text-white/50">
                    {files.length === 0 ? (
                        <>
                            Nothing is uploaded to this project yet.{' '}
                            <Link href={route('photos.create')} className="text-[#DC143C] hover:text-white">Upload a photo</Link>
                            {' or '}
                            <Link href={route('documents.create')} className="text-[#DC143C] hover:text-white">a document</Link>, then come back.
                        </>
                    ) : 'No file matches.'}
                </p>
            ) : (
                <div role={multiple ? 'group' : 'radiogroup'} aria-label="Files" className="grid max-h-[22rem] grid-cols-3 gap-3 overflow-y-auto sm:grid-cols-4">
                    {shown.map((file) => {
                        const selected = multiple ? isTicked(file) : chosen && chosen.kind === file.kind && chosen.id === file.id;
                        return (
                            <button
                                key={`${file.kind}-${file.id}`}
                                type="button"
                                role={multiple ? 'checkbox' : 'radio'}
                                aria-checked={!!selected}
                                onClick={() => (multiple ? toggle(file) : setChosen(selected ? null : file))}
                                className={`flex flex-col overflow-hidden rounded-xl bg-white/5 text-left transition focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60 ${selected ? 'ring-2 ring-[#DC143C]' : 'hover:bg-white/10'}`}
                            >
                                <span className="flex aspect-square items-center justify-center bg-black/20">
                                    {file.thumb_url
                                        ? <img loading="lazy" decoding="async" src={file.thumb_url} alt="" className="h-full w-full object-cover" />
                                        : <i aria-hidden="true" className={`fas ${isPdf(file) ? 'fa-file-pdf' : 'fa-file-image'} text-3xl text-rose-300`} />}
                                </span>
                                <span className="block truncate px-2 pt-1.5 text-xs font-medium text-white">{file.title}</span>
                                <span className="block truncate px-2 pb-1.5 text-[11px] text-white/45">
                                    {[file.kind === 'photo' ? 'Photo' : isPdf(file) ? 'PDF' : 'Image', formatDate(file.date)].filter(Boolean).join(' · ')}
                                </span>
                            </button>
                        );
                    })}
                </div>
            )}

            <div className="flex justify-end gap-3 pt-5 border-t border-white/10">
                <Button variant="secondary" onClick={onCancel} type="button">Cancel</Button>
                {multiple ? (
                    <Button type="button" onClick={() => onPick(ticked)} disabled={ticked.length === 0 || pending}>
                        {pending ? 'Using...' : ticked.length > 1 ? `Use These ${ticked.length} Files` : 'Use This File'}
                    </Button>
                ) : (
                    <Button type="button" onClick={() => chosen && onPick(chosen)} disabled={!chosen || pending}>{pending ? 'Using...' : 'Use This File'}</Button>
                )}
            </div>
        </div>
    );
}

/**
 * UploadedFileList in a dialog: for a page that needs a file for a receipt or
 * a floor plan. The page closes it once the chosen file is used (`pending`
 * meanwhile), so a failure leaves it open to choose again.
 */
export default function UploadedFilePicker({ show, projectId, title = 'Use a file already uploaded', imagesOnly = false, multiple = false, pending = false, onPick, onClose }) {
    return (
        <Modal show={show} onClose={onClose} maxWidth="2xl">
            <div className="p-8">
                <h2 className="text-xl font-bold text-white mb-6">{title}</h2>
                <UploadedFileList active={show} projectId={projectId} imagesOnly={imagesOnly} multiple={multiple} pending={pending} onPick={onPick} onCancel={onClose} />
            </div>
        </Modal>
    );
}
