import ResourceForm from '@/Components/ResourceForm';
import { timelineFields } from '@/Config/schemas/timeline';
import useActiveProjectId from '@/Hooks/useActiveProjectId';

export default function Create({ projects = [], zones = [], zone = null }) {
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
            initialData={{ status: 'pending', project_id: zone?.project_id ?? defaultProjectId, zone_id: zone?.id ?? '' }}
        />
    );
}
