import { describe, it, expect, vi } from 'vitest';
import axios from 'axios';
import { render, screen, fireEvent } from '@testing-library/react';

vi.mock('axios', () => ({
    default: {
        get: vi.fn(() => Promise.resolve({ data: { files: [
            { kind: 'photo', id: 4, title: 'Kitchen wall', mime_type: 'image/jpeg', url: '/p/4.jpg', thumb_url: '/t/4.jpg', date: '2026-11-24' },
            { kind: 'document', id: 9, title: 'Ground floor plan', mime_type: 'application/pdf', url: '/d/9.pdf', thumb_url: null, date: '2026-11-20' },
        ] } })),
    },
}));

import { UploadedFileList } from '../../../resources/js/Components/UploadedFilePicker';

describe('UploadedFileList', () => {
    it('lists the project\'s files, filters them, and hands back the chosen one', async () => {
        const onPick = vi.fn();
        render(<UploadedFileList projectId={5} onPick={onPick} onCancel={() => {}} />);

        expect(await screen.findByRole('radio', { name: /Kitchen wall/ })).toBeInTheDocument();
        expect(screen.getByRole('radio', { name: /Ground floor plan/ })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('radio', { name: 'Photos' }));
        expect(screen.queryByRole('radio', { name: /Ground floor plan/ })).toBeNull();

        expect(screen.getByRole('button', { name: 'Use This File' })).toBeDisabled();
        fireEvent.click(screen.getByRole('radio', { name: /Kitchen wall/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Use This File' }));
        expect(onPick).toHaveBeenCalledWith(expect.objectContaining({ kind: 'photo', id: 4 }));
    });

    it('leaves out PDFs where only an image will do, and finds by name', async () => {
        render(<UploadedFileList projectId={5} imagesOnly onPick={() => {}} onCancel={() => {}} />);
        expect(await screen.findByRole('radio', { name: /Kitchen wall/ })).toBeInTheDocument();
        expect(screen.queryByRole('radio', { name: /Ground floor plan/ })).toBeNull();

        fireEvent.change(screen.getByLabelText('Search'), { target: { value: 'nothing like it' } });
        expect(screen.getByText('No file matches.')).toBeInTheDocument();
    });

    it('clears a choice on a second click, and shows the file being used', async () => {
        const { rerender } = render(<UploadedFileList projectId={5} onPick={() => {}} onCancel={() => {}} />);
        const tile = await screen.findByRole('radio', { name: /Kitchen wall/ });
        fireEvent.click(tile);
        expect(tile).toHaveAttribute('aria-checked', 'true');
        fireEvent.click(tile);
        expect(tile).toHaveAttribute('aria-checked', 'false');

        fireEvent.click(tile);
        rerender(<UploadedFileList projectId={5} pending onPick={() => {}} onCancel={() => {}} />);
        expect(screen.getByRole('button', { name: 'Using...' })).toBeDisabled();
    });

    it('offers to try again when the files can\'t be loaded', async () => {
        axios.get.mockImplementationOnce(() => Promise.reject(new Error('down')));
        render(<UploadedFileList projectId={5} onPick={() => {}} onCancel={() => {}} />);
        fireEvent.click(await screen.findByRole('button', { name: 'Try again' }));
        expect(await screen.findByRole('radio', { name: /Kitchen wall/ })).toBeInTheDocument();
    });

    it('with multiple, ticks several files and hands them all back', async () => {
        const onPick = vi.fn();
        render(<UploadedFileList projectId={5} multiple onPick={onPick} onCancel={() => {}} />);
        const photo = await screen.findByRole('checkbox', { name: /Kitchen wall/ });
        const plan = screen.getByRole('checkbox', { name: /Ground floor plan/ });
        expect(screen.getByRole('button', { name: 'Use This File' })).toBeDisabled();
        fireEvent.click(photo);
        fireEvent.click(plan);
        fireEvent.click(screen.getByRole('button', { name: 'Use These 2 Files' }));
        expect(onPick).toHaveBeenCalledWith([expect.objectContaining({ id: 4 }), expect.objectContaining({ id: 9 })]);
    });
});
