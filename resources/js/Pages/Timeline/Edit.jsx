import ResourceForm from '@/Components/ResourceForm';
import { timelineFields } from '@/Config/schemas/timeline';

export default function Edit({ timeline, projects = [], zones = [] }) {
    return (
        <ResourceForm
            title={`Edit ${timeline.title}`}
            breadcrumbs={[
                { label: 'Timeline', href: route('timeline') },
                { label: timeline.title },
            ]}
            schema={timelineFields(projects, zones, { projectLocked: true, paymentLocked: !!timeline.payment_released_at })}
            method="patch"
            action={route('timelines.update', timeline.id)}
            cancelHref={route('timeline')}
            initialData={timeline}
        />
    );
}
