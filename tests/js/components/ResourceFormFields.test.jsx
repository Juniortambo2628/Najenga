import { describe, it, expect, vi } from 'vitest';
import { render, screen, fireEvent } from '@testing-library/react';
import ResourceFormFields from '../../../resources/js/Components/ResourceFormFields';
import { PROJECT_FIELDS } from '../../../resources/js/Config/schemas/project';
import { computeDefaults } from '../../../resources/js/Config/fieldBuilder';
import { timelineFields } from '../../../resources/js/Config/schemas/timeline';

describe('ResourceFormFields', () => {
    it('renders top-level field() builders as named, labelled inputs', () => {
        render(<ResourceFormFields schema={PROJECT_FIELDS} data={computeDefaults(PROJECT_FIELDS)} setData={vi.fn()} errors={{}} />);
        const name = screen.getByLabelText(/Project Name/);
        expect(name).toHaveAttribute('id', 'field-name');
        expect(screen.getByLabelText('Description').tagName).toBe('TEXTAREA');
        expect(document.getElementById('field-undefined')).toBeNull();
    });

    it('sets the field it belongs to when typed into', () => {
        const setData = vi.fn();
        render(<ResourceFormFields schema={PROJECT_FIELDS} data={computeDefaults(PROJECT_FIELDS)} setData={setData} errors={{}} />);
        fireEvent.change(screen.getByLabelText(/Project Name/), { target: { value: 'Ruiru warehouse' } });
        expect(setData).toHaveBeenCalledWith('name', 'Ruiru warehouse');
    });

    it('lists the chosen project\'s zones, clears the zone when the project changes, and hides it without zones', () => {
        const projects = [{ id: 5, name: 'Karen house' }, { id: 6, name: 'Ruiru flats' }];
        const zones = [{ id: 1, project_id: 5, name: 'Kitchen' }, { id: 2, project_id: 5, name: 'Garden' }];
        const schema = timelineFields(projects, zones);
        const setData = vi.fn();

        const { rerender } = render(<ResourceFormFields schema={schema} data={{ ...computeDefaults(schema), project_id: 5, zone_id: 1 }} setData={setData} errors={{}} />);
        const zone = screen.getByLabelText('Zone');
        expect([...zone.options].map((o) => o.text)).toEqual(['No zone', 'Kitchen', 'Garden']);

        fireEvent.change(screen.getByLabelText('Project'), { target: { value: '6' } });
        expect(setData).toHaveBeenCalledWith('project_id', '6');
        expect(setData).toHaveBeenCalledWith('zone_id', '');

        rerender(<ResourceFormFields schema={schema} data={{ ...computeDefaults(schema), project_id: 6 }} setData={setData} errors={{}} />);
        expect(screen.queryByLabelText('Zone')).toBeNull();
    });
});
