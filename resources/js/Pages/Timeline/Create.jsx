import ResourceForm from '@/Components/ResourceForm';
import { timelineFields } from '@/Config/schemas/timeline';
import useActiveProjectId from '@/Hooks/useActiveProjectId';

export default function Create({ projects = [], zones = [] }) {
    const [activeProjectId] = useActiveProjectId();
    const defaultProjectId = projects.some((project) => String(project.id) === String(activeProjectId))
        ? activeProjectId
        : (projects[0]?.id || '');
    return (
        <ResourceForm
            title="Add Milestone"
            breadcrumbs={[
                { label: 'Timeline', href: route('timeline') },
                { label: 'Create' },
            ]}
            schema={timelineFields(projects, zones)}
            method="post"
            action={route('timelines.store')}
            cancelHref={route('timeline')}
            initialData={{ status: 'pending', project_id: defaultProjectId }}
        />
    );
}
