<?php

namespace App\Services\Receipts;

use App\Models\Expense;
use App\Models\Receipt;
use Illuminate\Support\Collection;

/**
 * Does a receipt back up its expense? Compares what was read off the receipt
 * (the reader's own values, kept apart from anything typed in) with what the
 * expense says, and looks for other expenses that record the same payment.
 *
 * Each check is 'match', 'differs' or 'unknown' (nothing to compare).
 */
class ReceiptChecks
{
    /** A reading at least this sure (0–1) is clear enough to verify itself. */
    public const CLEAR_CONFIDENCE = 0.85;

    /**
     * @return array{amount: string, reference: string, date: string, clear: bool, edited: bool, duplicates: array<int, array<string, mixed>>, agrees: bool, problems: array<int, string>}
     */
    public function check(Receipt $receipt, ?Collection $duplicates = null): array
    {
        $expense = $receipt->expense;
        $reading = self::reading($receipt);

        $amount = $this->compareAmount($reading['amount'], $expense?->amount);
        $reference = $this->compareReference($reading['reference_number'], $expense?->reference_number);
        $date = $this->compareDate($reading['date'], $expense?->expense_date);
        $duplicates ??= $expense ? $this->duplicatesOf(collect([$expense]))->get($expense->id, collect()) : collect();

        $problems = array_values(array_filter([
            $amount === 'differs' ? 'Amount differs from the expense' : null,
            $reference === 'differs' ? 'Reference differs from the expense' : null,
            $date === 'differs' ? 'Date differs from the expense' : null,
            $duplicates->isNotEmpty() ? 'Same payment as ' . $duplicates->count() . ' other expense' . ($duplicates->count() > 1 ? 's' : '') : null,
        ]));

        $clear = $this->isClear($receipt, $reading);

        return [
            'amount' => $amount,
            'reference' => $reference,
            'date' => $date,
            'clear' => $clear,
            'edited' => (bool) ($reading['edited'] ?? false),
            'duplicates' => $duplicates->map(fn (Expense $e) => [
                'id' => $e->id,
                'title' => $e->title,
                'amount' => $e->amount,
                'expense_date' => $e->expense_date,
                'reference_number' => $e->reference_number,
            ])->values()->all(),
            // Everything there is to compare agrees, and the amount at least was compared.
            'agrees' => $amount === 'match' && $reference !== 'differs' && $date !== 'differs' && $duplicates->isEmpty(),
            'problems' => $problems,
        ];
    }

    /**
     * Checks for many receipts with two queries for duplicates, not two each.
     *
     * @param  Collection<int, Receipt>  $receipts  with their expense loaded
     * @return Collection<int, array<string, mixed>>  keyed by receipt id
     */
    public function checkMany(Collection $receipts): Collection
    {
        $expenses = $receipts->pluck('expense')->filter();
        $duplicates = $this->duplicatesOf($expenses);

        return $receipts->mapWithKeys(fn (Receipt $receipt) => [
            $receipt->id => $this->check($receipt, $duplicates->get($receipt->expense_id, collect())),
        ]);
    }

    /**
     * Mark a waiting receipt auto-verified when its reading is clear, it was
     * read (not typed), and it agrees with the expense. Returns whether it did.
     */
    public function autoVerify(Receipt $receipt): bool
    {
        if (($receipt->verification_status ?? 'pending') !== 'pending' || ! self::hasReading($receipt)) {
            return false;
        }

        $result = $this->check($receipt->loadMissing('expense'));
        if (! $result['agrees'] || ! $result['clear'] || ($result['reference'] === 'unknown' && $result['date'] === 'unknown')) {
            return false;
        }

        $receipt->update([
            'verification_status' => 'auto_verified',
            'needs_verification' => false,
            'reviewed_by' => null,
            'reviewed_at' => now(),
        ]);

        return true;
    }

    /**
     * What the reader found on the receipt. Prefers the reading kept when it
     * was uploaded (ocr_data._reading); falls back to the extracted columns.
     *
     * @return array{amount: mixed, reference_number: ?string, date: ?string, needs_check: bool, edited?: bool}
     */
    public static function reading(Receipt $receipt): array
    {
        $kept = is_array($receipt->ocr_data) ? ($receipt->ocr_data['_reading'] ?? null) : null;
        if (is_array($kept)) {
            return [
                'amount' => $kept['amount'] ?? null,
                'reference_number' => $kept['reference_number'] ?? null,
                'date' => $kept['date'] ?? null,
                'needs_check' => (bool) ($kept['needs_check'] ?? false),
                'edited' => (bool) ($kept['edited'] ?? false),
            ];
        }

        return [
            'amount' => $receipt->extracted_amount,
            'reference_number' => $receipt->extracted_receipt_id,
            'date' => $receipt->extracted_date?->toDateString(),
            'needs_check' => (bool) $receipt->needs_verification,
        ];
    }

    public static function hasReading(Receipt $receipt): bool
    {
        return is_array($receipt->ocr_data) && is_array($receipt->ocr_data['_reading'] ?? null);
    }

    /**
     * Other expenses recording the same payment as each of these: the same
     * reference (6+ characters), or the same amount, date and recipient.
     * Only expenses in the same project, or by the same person when there is
     * no project, count.
     *
     * @param  Collection<int, Expense>  $expenses
     * @return Collection<int, Collection<int, Expense>>  keyed by expense id
     */
    public function duplicatesOf(Collection $expenses): Collection
    {
        $expenses = $expenses->filter()->unique('id')->values();
        if ($expenses->isEmpty()) {
            return collect();
        }

        $refs = $expenses->pluck('reference_number')->filter(fn ($r) => is_string($r) && strlen(trim($r)) >= 6)->map(fn ($r) => strtoupper(trim($r)))->unique()->values();
        $amounts = $expenses->filter(fn ($e) => $e->recipient && (float) $e->amount > 0)->pluck('amount')->unique()->values();

        if ($refs->isEmpty() && $amounts->isEmpty()) {
            return collect();
        }

        $candidates = Expense::query()
            ->where(function ($q) use ($refs, $amounts) {
                if ($refs->isNotEmpty()) {
                    $q->orWhereIn(\Illuminate\Support\Facades\DB::raw('UPPER(reference_number)'), $refs->all());
                }
                if ($amounts->isNotEmpty()) {
                    $q->orWhereIn('amount', $amounts->all());
                }
            })
            ->get(['id', 'user_id', 'project_id', 'title', 'amount', 'expense_date', 'recipient', 'reference_number']);

        return $expenses->mapWithKeys(fn (Expense $expense) => [
            $expense->id => $candidates->filter(fn (Expense $other) => $other->id !== $expense->id
                && $this->sameScope($expense, $other)
                && $this->samePayment($expense, $other))->values(),
        ])->filter(fn (Collection $found) => $found->isNotEmpty());
    }

    private function sameScope(Expense $a, Expense $b): bool
    {
        return $a->project_id
            ? (int) $a->project_id === (int) $b->project_id
            : ! $b->project_id && (int) $a->user_id === (int) $b->user_id;
    }

    private function samePayment(Expense $a, Expense $b): bool
    {
        $ref = fn ($r) => is_string($r) ? strtoupper(trim($r)) : '';
        if (strlen($ref($a->reference_number)) >= 6 && $ref($a->reference_number) === $ref($b->reference_number)) {
            return true;
        }

        return $a->recipient && $b->recipient
            && abs((float) $a->amount - (float) $b->amount) < 0.01
            && $this->dateString($a->expense_date) === $this->dateString($b->expense_date)
            && $this->normalName($a->recipient) === $this->normalName($b->recipient);
    }

    private function isClear(Receipt $receipt, array $reading): bool
    {
        if ($reading['needs_check']) {
            return false;
        }
        $confidence = $receipt->ocr_confidence !== null ? (float) $receipt->ocr_confidence : null;
        if ($confidence === null) {
            // A PDF's own text, or a reading kept without a figure, is exact.
            return self::hasReading($receipt);
        }

        return ($confidence > 1 ? $confidence / 100 : $confidence) >= self::CLEAR_CONFIDENCE;
    }

    private function compareAmount(mixed $read, mixed $expected): string
    {
        if ($read === null || $read === '' || $expected === null) {
            return 'unknown';
        }

        return abs((float) $read - (float) $expected) < 0.01 ? 'match' : 'differs';
    }

    private function compareReference(?string $read, ?string $expected): string
    {
        $read = strtoupper(trim((string) $read));
        $expected = strtoupper(trim((string) $expected));
        if ($read === '' || $expected === '') {
            return 'unknown';
        }

        return $read === $expected ? 'match' : 'differs';
    }

    private function compareDate(mixed $read, mixed $expected): string
    {
        $read = $this->dateString($read);
        $expected = $this->dateString($expected);
        if (! $read || ! $expected) {
            return 'unknown';
        }

        return $read === $expected ? 'match' : 'differs';
    }

    private function dateString(mixed $date): ?string
    {
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        return is_string($date) && $date !== '' ? substr($date, 0, 10) : null;
    }

    private function normalName(string $name): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($name));
    }
}
