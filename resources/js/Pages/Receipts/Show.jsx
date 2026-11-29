import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import DetailPage, { DetailRows } from '@/Components/DetailPage';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextArea from '@/Components/TextArea';
import FilePreview from '@/Components/FilePreview';
import StatusBadge from '@/Components/StatusBadge';
import { formatCurrency, formatCurrencyCompact } from '@/Config/currencies';
import useAction, { visit } from '@/Hooks/useAction';
import useVisibleActions from '@/Hooks/useVisibleActions';
import titleCase from '@/Utils/titleCase';
import formatDate from '@/Utils/formatDate';

const STATUS_LABELS = {
    pending: 'Waiting for a check',
    verified: 'Verified',
    auto_verified: 'Auto-verified',
    rejected: 'Rejected',
};

const sameAmount = (a, b) => a != null && b != null && Math.abs(Number(a) - Number(b)) < 0.01;
const sameRef = (a, b) => !!a && !!b && a.trim().toUpperCase() === b.trim().toUpperCase();

const CHECK_LABELS = { match: 'Matches', differs: 'Differs', unknown: '—' };

/**
 * How the receipt compares with its expense, for the summary cards: what was
 * read off the receipt, and whether it agrees with what the expense says.
 * `checks` is the server's comparison (amount, reference, date, duplicates).
 */
export function receiptChecks(receipt, expense, checks = null) {
    const currency = expense?.currency;
    const read = receipt.extracted_amount;
    const ref = receipt.extracted_receipt_id;
    const amountState = checks?.amount ?? (read != null && expense ? (sameAmount(read, expense.amount) ? 'match' : 'differs') : 'unknown');
    const refState = checks?.reference ?? (ref && expense?.reference_number ? (sameRef(ref, expense.reference_number) ? 'match' : 'differs') : 'unknown');
    const dateState = checks?.date ?? 'unknown';
    const duplicates = checks?.duplicates ?? [];

    let amountHint = 'Nothing read yet';
    if (read != null) amountHint = !expense || amountState === 'match' ? `Read ${formatCurrency(read, currency)}` : `Read ${formatCurrency(read, currency)}, expense says ${formatCurrencyCompact(expense.amount, currency)}`;

    let refHint = 'Nothing read yet';
    if (ref && expense?.reference_number) refHint = refState === 'match' ? ref : `Read ${ref}, expense says ${expense.reference_number}`;
    else if (ref) refHint = `Read ${ref}; the expense has none`;

    const readDate = receipt.extracted_date ? formatDate(receipt.extracted_date) : null;
    let dateHint = readDate ? `Read ${readDate}` : 'Nothing read yet';
    if (dateState === 'differs' && expense) dateHint = `Read ${readDate}, expense says ${formatDate(expense.expense_date)}`;

    return [
        { label: 'Amount', value: CHECK_LABELS[amountState], icon: 'fa-receipt', hint: amountHint },
        { label: 'Reference', value: CHECK_LABELS[refState], icon: 'fa-hashtag', hint: refHint },
        { label: 'Date', value: CHECK_LABELS[dateState], icon: 'fa-calendar-day', hint: dateHint },
        {
            label: 'Same payment',
            value: duplicates.length ? `${duplicates.length} other` : 'None',
            icon: 'fa-clone',
            hint: duplicates.length ? 'Recorded on another expense too' : 'No other expense records it',
        },
    ];
}

/** True while typing, so the review shortcuts leave the keys alone. */
const typing = (target) => ['INPUT', 'TEXTAREA', 'SELECT'].includes(target?.tagName) || target?.isContentEditable;

/**
 * One receipt: the file fills the page, what was read off it sits in the side
 * panel, and the summary cards say whether it agrees with its expense.
 * Checking it (verify, reject, read it again) is done from the toolbar.
 */
export default function Show({ receipt, fileUrl, checks = null, review = null }) {
    const expense = receipt.expense;
    const status = receipt.verification_status || 'pending';
    const name = receipt.original_name || receipt.filename || `Receipt #${receipt.id}`;
    const { canEdit, visible } = useVisibleActions();
    const [rejecting, setRejecting] = useState(false);
    const [reason, setReason] = useState('');
    const [reasonError, setReasonError] = useState(null);
    const inQueue = !!review;

    // In the review queue, verifying or rejecting moves straight on to the next.
    const setStatus = useAction((value, extra = {}) => visit('patch', route('receipts.update', receipt.id), { verification_status: value, next: inQueue, ...extra }), {
        error: "Couldn't update the receipt",
        key: () => 'status',
    });
    const reject = useAction(() => visit('patch', route('receipts.update', receipt.id), { verification_status: 'rejected', rejection_reason: reason, next: inQueue }), {
        error: false,
        key: () => 'reject',
        onSuccess: () => { setRejecting(false); setReason(''); },
        onError: (err) => setReasonError(err?.errors?.rejection_reason || "Couldn't reject the receipt"),
    });
    const readAgain = useAction(() => visit('post', route('receipts.read-again', receipt.id)), {
        error: "Couldn't read the receipt",
        key: () => 'read',
    });

    const busy = setStatus.pending || readAgain.pending || reject.pending;
    const skipHref = route('receipts.review', { after: receipt.id });

    const openReject = () => { setReasonError(null); setRejecting(true); };

    // V verify, R reject, N next (skip) — only in the queue, never while typing.
    useEffect(() => {
        if (!inQueue || !canEdit) return undefined;
        const onKey = (e) => {
            if (rejecting || busy || e.metaKey || e.ctrlKey || e.altKey || typing(e.target)) return;
            const key = e.key.toLowerCase();
            if (key === 'v') { e.preventDefault(); setStatus.run('verified'); }
            if (key === 'r') { e.preventDefault(); openReject(); }
            if (key === 'n') { e.preventDefault(); router.visit(skipHref); }
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [inQueue, canEdit, rejecting, busy, skipHref]);

    const queueActions = [
        { id: 'verify', label: 'Verify & next', icon: 'fa-circle-check', variant: 'primary', disabled: busy, onClick: () => setStatus.run('verified') },
        { id: 'reject', label: 'Reject & next', icon: 'fa-circle-xmark', variant: 'danger', disabled: busy, onClick: openReject },
        { id: 'skip', label: 'Skip', icon: 'fa-forward', href: skipHref },
    ];
    const statusActions = [
        status !== 'verified' && { id: 'verify', label: 'Mark Verified', icon: 'fa-circle-check', variant: 'primary', disabled: busy, onClick: () => setStatus.run('verified') },
        status !== 'rejected' && { id: 'reject', label: 'Reject', icon: 'fa-circle-xmark', variant: 'danger', disabled: busy, onClick: openReject },
        status !== 'pending' && { id: 'pending', label: 'Back to Waiting', icon: 'fa-hourglass-half', disabled: busy, onClick: () => setStatus.run('pending') },
    ].filter(Boolean);

    return (
        <AuthenticatedLayout>
            <DetailPage
                title={expense ? titleCase(expense.title) : name}
                subtitle={inQueue ? `${name} · ${review.position ? `${review.position} of ${review.remaining}` : review.remaining} waiting for a check` : name}
                parent={{ label: 'Receipts', href: route('receipts.index') }}
                badges={<StatusBadge status={status} />}
                summary={receiptChecks(receipt, expense, checks)}
                main={{ title: name, icon: 'fa-file-invoice' }}
                details={{
                    title: 'What we read',
                    icon: 'fa-wand-magic-sparkles',
                    subtitle: STATUS_LABELS[status] || titleCase(status),
                    rows: [
                        { label: 'Paid to', value: receipt.extracted_merchant },
                        { label: 'Amount', value: receipt.extracted_amount != null ? formatCurrency(receipt.extracted_amount, expense?.currency) : null, mono: true },
                        { label: 'Date', value: formatDate(receipt.extracted_date) },
                        { label: 'Reference', value: receipt.extracted_receipt_id, mono: true },
                    ],
                    content: (
                        <>
                            {status === 'rejected' && receipt.rejection_reason && (
                                <div className="rounded-xl border border-red-500/30 bg-red-500/10 p-3 text-sm">
                                    <p className="font-medium text-red-300"><i aria-hidden="true" className="fas fa-circle-xmark mr-1.5" />Rejected</p>
                                    <p className="mt-1 text-gray-300">{receipt.rejection_reason}</p>
                                </div>
                            )}
                            {checks?.problems?.length > 0 && (
                                <div className="rounded-xl border border-amber-400/30 bg-amber-400/10 p-3 text-sm">
                                    <p className="font-medium text-amber-300"><i aria-hidden="true" className="fas fa-triangle-exclamation mr-1.5" />Check this receipt</p>
                                    <ul className="mt-1 space-y-1 text-gray-300">
                                        {checks.problems.map((problem) => <li key={problem}>{problem}</li>)}
                                    </ul>
                                    {checks.duplicates?.length > 0 && (
                                        <ul className="mt-2 space-y-1 border-t border-amber-400/20 pt-2 text-xs text-gray-400">
                                            {checks.duplicates.map((other) => (
                                                <li key={other.id}>
                                                    <Link href={route('expenses.show', other.id)} className="text-gray-200 underline-offset-2 hover:underline">
                                                        {titleCase(other.title)}
                                                    </Link>
                                                    {' · '}{formatCurrency(other.amount, expense?.currency)} · {formatDate(other.expense_date)}
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            )}
                            {receipt.extracted_text && (
                                <details className="rounded-xl border border-white/10 bg-white/[0.03] p-3 text-sm">
                                    <summary className="cursor-pointer text-gray-300">Text on the receipt</summary>
                                    <p className="mt-2 whitespace-pre-wrap text-xs leading-relaxed text-gray-400">{receipt.extracted_text}</p>
                                </details>
                            )}
                            <DetailRows
                                className="grid grid-cols-1 gap-4 border-t border-white/10 pt-5"
                                rows={[
                                    expense && { label: 'Expense', value: [titleCase(expense.title), formatDate(expense.expense_date)].filter(Boolean).join(' · ') },
                                    expense?.project && { label: 'Project', value: expense.project.name },
                                    receipt.reviewed_at && { label: status === 'auto_verified' ? 'Verified itself' : 'Checked by', value: [receipt.reviewer?.name ?? (status === 'auto_verified' ? 'It agreed with the expense' : null), formatDate(receipt.reviewed_at)].filter(Boolean).join(' · ') },
                                    { label: 'Read with', value: receipt.ocr_confidence != null ? `${Math.round(Number(receipt.ocr_confidence) * (Number(receipt.ocr_confidence) <= 1 ? 100 : 1))}%${receipt.ocr_provider ? ` · ${receipt.ocr_provider}` : ''}` : receipt.ocr_provider },
                                    { label: 'File', value: receipt.filename, mono: true },
                                    { label: 'Added', value: formatDate(receipt.created_at) },
                                ]}
                            />
                        </>
                    ),
                }}
                actions={[
                    ...visible([
                        ...(inQueue ? queueActions : statusActions),
                        { id: 'read', label: readAgain.pending ? 'Reading…' : 'Read Again', icon: 'fa-rotate', disabled: busy, onClick: () => readAgain.run() },
                        !inQueue && status === 'pending' && { id: 'queue', label: 'Review waiting', icon: 'fa-list-check', href: route('receipts.review') },
                    ].filter(Boolean)),
                    expense && { id: 'expense', label: 'Open Expense', icon: 'fa-receipt', href: route('expenses.show', expense.id), readOnly: true },
                    fileUrl && { id: 'download', label: 'Download', icon: 'fa-download', href: fileUrl, download: true, readOnly: true },
                ].filter(Boolean)}
            >
                <FilePreview url={fileUrl} mime={receipt.mime_type} name={name} empty={{ icon: 'fa-file-image', title: 'No file', message: "This receipt's file is no longer on its expense." }} />
            </DetailPage>

            <Modal show={rejecting} onClose={() => setRejecting(false)} maxWidth="md">
                <form
                    className="p-8"
                    onSubmit={(e) => { e.preventDefault(); setReasonError(null); reject.run(); }}
                >
                    <h2 className="text-xl font-bold text-white mb-2">Reject this receipt</h2>
                    <p className="text-sm text-gray-400 mb-6">
                        {expense?.user_id ? 'Whoever uploaded it is told why, so they can send a clearer copy or fix the expense.' : 'Say why, so it can be put right.'}
                    </p>
                    <InputLabel htmlFor="receipt-rejection-reason" value="Why is it rejected?" />
                    <TextArea
                        id="receipt-rejection-reason"
                        autoFocus
                        rows={3}
                        value={reason}
                        onChange={(e) => setReason(e.target.value)}
                        aria-invalid={!!reasonError}
                        aria-describedby={reasonError ? 'receipt-rejection-reason-error' : undefined}
                        placeholder="The amount is cut off; this is the wrong payment…"
                        className="mt-1 block w-full"
                    />
                    <InputError id="receipt-rejection-reason-error" message={reasonError} className="mt-1" />
                    <div className="flex justify-end gap-3 pt-5 mt-5 border-t border-white/10">
                        <Button variant="secondary" type="button" onClick={() => setRejecting(false)}>Cancel</Button>
                        <Button variant="danger" type="submit" disabled={reject.pending || !reason.trim()}>
                            {reject.pending ? 'Rejecting…' : inQueue ? 'Reject & next' : 'Reject'}
                        </Button>
                    </div>
                </form>
            </Modal>
        </AuthenticatedLayout>
    );
}
