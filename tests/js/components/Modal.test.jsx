import { describe, it, expect } from 'vitest';
import { render, screen } from '@testing-library/react';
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

describe('Date and time fields', () => {
    it('fill their column on iOS (appearance-none) and keep their height when empty', () => {
        render(<><TextInput type="date" aria-label="Due" /><TextInput aria-label="Title" /></>);
        expect(screen.getByLabelText('Due').className).toMatch(/appearance-none.*min-h-\[2\.875rem\]/);
        expect(screen.getByLabelText('Title').className).not.toMatch(/appearance-none/);
        expect(screen.getByLabelText('Title').className).toMatch(/min-w-0 max-w-full/);
    });
});
