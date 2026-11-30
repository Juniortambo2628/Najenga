import { describe, it, expect } from 'vitest';
import { receiptFields, withRowIds } from '../../../resources/js/Components/ExpenseSheet';

describe('the expense sheet\'s receipt fields', () => {
    it('reads the upload reader\'s merchant and total as the row\'s title and amount', () => {
        expect(receiptFields({ merchant: 'Kamau Hardware', total: 4350, date: '2026-11-05' })).toMatchObject({ title: 'Kamau Hardware', amount: 4350, date: '2026-11-05' });
    });

    it('keeps title and amount from the in-place reader, and copes with nothing read', () => {
        expect(receiptFields({ title: 'Cement', amount: 900 })).toMatchObject({ title: 'Cement', amount: 900 });
        expect(receiptFields(null)).toEqual({});
    });

    it('gives every row its own id, so a change to one row reaches that row only', () => {
        const rows = withRowIds([{ id: 7, title: 'Sand' }, { id: 8, title: 'Cement' }, { title: 'Draft' }, { _rowId: 'kept', title: 'Pasted' }]);
        expect(rows.map((r) => r._rowId).slice(0, 2)).toEqual(['expense-7', 'expense-8']);
        expect(rows[2]._rowId).toMatch(/^_draft_/);
        expect(rows[3]._rowId).toBe('kept');
        expect(new Set(rows.map((r) => r._rowId)).size).toBe(4);
    });
});
