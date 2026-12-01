import { describe, it, expect } from 'vitest';
import { render, screen, fireEvent } from '@testing-library/react';
import { vi } from 'vitest';
import Button from '../../../resources/js/Components/Button';
import Modal from '../../../resources/js/Components/Modal';
import TextInput from '../../../resources/js/Components/TextInput';

describe('Modal on a phone', () => {
    it('sets its panel\'s width on phones too, not only from sm up', () => {
        // Left to its content (sm:w-full alone), iOS Safari drew a short form
        // in a narrow panel and a long select option past the screen's edge.
        render(<Modal show onClose={() => {}} maxWidth="md"><p>A short form</p></Modal>);
        const panel = screen.getByText('A short form').closest('.shadow-2xl');
        const classes = panel.className.split(/\s+/);
        expect(classes).toContain('w-full');
        expect(classes).toContain('min-w-0');
        expect(classes).toContain('sm:max-w-md');
    });
});

describe('A dialog with a title and a footer (a form)', () => {
    it('keeps the title and the buttons in view, and scrolls only the body', () => {
        const onSubmit = vi.fn((e) => e.preventDefault());
        render(
            <Modal show sheet onClose={() => {}} maxWidth="md" title="Add a to-do" footer={<Button type="submit" form="t-form">Add To-do</Button>}>
                <form id="t-form" onSubmit={onSubmit}><input aria-label="What needs doing?" /></form>
            </Modal>,
        );
        const dialog = screen.getByRole('dialog', { name: 'Add a to-do' });
        const body = screen.getByLabelText('What needs doing?').closest('.overflow-y-auto');
        const button = screen.getByRole('button', { name: 'Add To-do' });
        expect(body).not.toBeNull();
        // The button and the title sit outside the part that scrolls.
        expect(body.contains(button)).toBe(false);
        expect(body.contains(screen.getByRole('heading', { name: 'Add a to-do' }))).toBe(false);
        expect(dialog.contains(button)).toBe(true);
        // And the footer's button still submits the form.
        fireEvent.click(button);
        expect(onSubmit).toHaveBeenCalled();
    });
});

describe('A dialog that draws its own title bar (a preview)', () => {
    it('keeps its own layout: the sheet is asked for, not guessed from title and footer', () => {
        render(
            <Modal show onClose={() => {}} title="Invoice.pdf" footer={<span>Page 1</span>}>
                <h3>Invoice.pdf</h3>
            </Modal>,
        );
        // One title (its own), not the kit's as well.
        expect(screen.getAllByText('Invoice.pdf')).toHaveLength(1);
        expect(screen.queryByRole('heading', { level: 2 })).toBeNull();
    });
});

describe('Date and time fields', () => {
    it('fill their column on iOS (appearance-none) and keep their height when empty', () => {
        render(<><TextInput type="date" aria-label="Due" /><TextInput aria-label="Title" /></>);
        expect(screen.getByLabelText('Due').className).toMatch(/appearance-none.*min-h-\[2\.875rem\]/);
        expect(screen.getByLabelText('Title').className).not.toMatch(/appearance-none/);
        expect(screen.getByLabelText('Title').className).toMatch(/min-w-0 max-w-full/);
    });
});
