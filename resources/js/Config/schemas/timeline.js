import { field, group } from '@/Config/fieldBuilder';
import { zoneField } from '@/Config/schemas/zone';

const MILESTONE_STATUSES = [
    { value: 'pending', label: 'Pending' },
    { value: 'in_progress', label: 'In Progress' },
    { value: 'completed', label: 'Completed' },
    { value: 'delayed', label: 'Delayed' },
];

/** On the edit form the project stays as it is (a milestone doesn't move project): `projectLocked`. */
export const timelineFields = (projects = [], zones = [], { projectLocked = false } = {}) => [
    field('title').text().label('Title').placeholder('Enter milestone title').required(),
    field('description').textarea().label('Description').rows(3).placeholder('Enter description'),
    group('Project & Zone',
        field('project_id').select().label('Project').placeholder('Select a project')
            .options(projects.map((project) => ({ value: project.id, label: project.name })))
            .disabled(projectLocked),
        zoneField(zones),
    ),
    group('Dates & Status',
        field('start_date').date().label('Start Date'),
        field('end_date').date().label('End Date'),
    ),
    field('status').select().label('Status').options(MILESTONE_STATUSES),
];

export const TIMELINE_FIELDS = timelineFields();
