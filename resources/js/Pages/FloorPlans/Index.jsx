import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { useMemo, useRef, useState } from 'react';
import DashboardPage from '@/Components/DashboardPage';
import EmptyState from '@/Components/EmptyState';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';
import SelectInput from '@/Components/SelectInput';
import useActiveProjectId from '@/Hooks/useActiveProjectId';
import useRole from '@/Hooks/useRole';
import useAction, { visit } from '@/Hooks/useAction';
import { editableProjects } from '@/Hooks/useVisibleActions';
import { rootBreadcrumbs } from '@/Config/navigation';
import { fileToPlanImage, urlToPlanImage } from '@/Utils/planImage';

/** Add a plan: from a PDF or a photo of a paper plan, or from a drawing already uploaded. */
function AddPlanModal({ show, onClose, projects, drawings, projectId }) {
    const [form, setForm] = useState({ project_id: '', title: '', drawing_id: '' });
    const [file, setFile] = useState(null);
    const fileInput = useRef(null);
    const [errors, setErrors] = useState({});
    const chosenProject = projectId ?? form.project_id;
    const projectDrawings = drawings.filter((d) => String(d.project_id) === String(chosenProject));

    const save = useAction(
        async () => {
            const drawing = drawings.find((d) => String(d.id) === String(form.drawing_id));
            const image = file ? await fileToPlanImage(file) : await urlToPlanImage(drawing.url, drawing.mime_type);
            const data = new FormData();
            data.append('project_id', chosenProject);
            data.append('title', form.title || drawing?.title || 'Floor plan');
            data.append('image', image.blob, image.name);
            data.append('width', image.width);
            data.append('height', image.height);
            if (drawing) data.append('document_id', drawing.id);
            return visit('post', route('floor-plans.store'), data, { forceFormData: true });
        },
        { key: () => 'add', onError: (err) => setErrors(err?.errors || {}) },
    );

    const close = () => {
        onClose();
        setForm({ project_id: '', title: '', drawing_id: '' });
        setFile(null);
        setErrors({});
    };

    const submit = (e) => {
        e.preventDefault();
        if (!chosenProject) return setErrors({ project_id: 'Choose the project.' });
        if (!file && !form.drawing_id) return setErrors({ image: 'Choose a PDF or a photo of the plan.' });
        setErrors({});
        save.run();
    };

    return (
        <Modal show={show} onClose={close} maxWidth="md">
            <div className="p-8">
                <h2 className="text-xl font-bold text-white mb-6">Add a floor plan</h2>
                <form onSubmit={submit} className="space-y-5">
                    {!projectId && (
                        <div>
                            <InputLabel htmlFor="plan-project-id" value="Project" />
                            <SelectInput
                                id="plan-project-id"
                                value={form.project_id}
                                onChange={(e) => setForm({ ...form, project_id: e.target.value, drawing_id: '' })}
                                placeholder="Select a project"
                                aria-invalid={!!errors.project_id}
                                aria-describedby={errors.project_id ? 'plan-project-id-error' : undefined}
                                className="mt-1 block w-full"
                            >
                                {projects.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                            </SelectInput>
                            <InputError id="plan-project-id-error" message={errors.project_id} className="mt-1" />
                        </div>
                    )}
                    <div>
                        <InputLabel htmlFor="plan-title" value="Name" />
                        <TextInput
                            id="plan-title"
                            value={form.title}
                            onChange={(e) => setForm({ ...form, title: e.target.value })}
                            placeholder="Ground floor"
                            aria-invalid={!!errors.title}
                            aria-describedby={errors.title ? 'plan-title-error' : undefined}
                            className="mt-1 block w-full"
                        />
                        <InputError id="plan-title-error" message={errors.title} className="mt-1" />
                    </div>
                    <div>
                        <InputLabel htmlFor="plan-file" value="The plan: a PDF, or a photo of a paper plan" />
                        <input
                            ref={fileInput}
                            id="plan-file"
                            type="file"
                            accept="application/pdf,image/jpeg,image/png,image/webp"
                            onChange={(e) => {
                                setFile(e.target.files?.[0] || null);
                                setForm({ ...form, drawing_id: '' });
                            }}
                            aria-invalid={!!errors.image}
                            aria-describedby={errors.image ? 'plan-file-error' : 'plan-file-hint'}
                            className="sr-only"
                        />
                        <div className="mt-1 flex items-center gap-3">
                            <Button type="button" variant="secondary" onClick={() => fileInput.current?.click()}>
                                <i aria-hidden="true" className="fas fa-cloud-upload-alt mr-2" />Choose file
                            </Button>
                            <span className="min-w-0 truncate text-sm text-gray-400">{file ? file.name : 'No file chosen'}</span>
                        </div>
                        <p id="plan-file-hint" className="text-xs text-gray-400 mt-1">For a PDF, its first page is used.</p>
                        <InputError id="plan-file-error" message={errors.image} className="mt-1" />
                    </div>
                    {projectDrawings.length > 0 && (
                        <div>
                            <InputLabel htmlFor="plan-drawing" value="Or a drawing already in Documents" />
                            <SelectInput
                                id="plan-drawing"
                                value={form.drawing_id}
                                onChange={(e) => {
                                    setForm({ ...form, drawing_id: e.target.value });
                                    setFile(null);
                                }}
                                placeholder="None"
                                aria-invalid={!!errors.document_id}
                                aria-describedby={errors.document_id ? 'plan-drawing-error' : undefined}
                                className="mt-1 block w-full"
                            >
                                {projectDrawings.map((d) => <option key={d.id} value={d.id}>{d.title}</option>)}
                            </SelectInput>
                            <InputError id="plan-drawing-error" message={errors.document_id} className="mt-1" />
                        </div>
                    )}
                    <div className="flex justify-end gap-3 pt-5 border-t border-white/10">
                        <Button variant="secondary" onClick={close} type="button">Cancel</Button>
                        <Button type="submit" disabled={save.pending}>
                            {save.pending ? 'Preparing...' : 'Add Plan'}
                        </Button>
                    </div>
                </form>
            </div>
        </Modal>
    );
}

function PlanGrid({ plans }) {
    return (
        <div className="grid gap-4 md:grid-cols-2 2xl:grid-cols-3">
            {plans.map((plan) => (
                <Link
                    key={plan.id}
                    href={route('floor-plans.show', plan.id)}
                    className="panel group flex flex-col gap-4 p-5 transition hover:border-rose-300/30 focus:outline-none focus-visible:ring-2 focus-visible:ring-rose-400/60"
                >
                    <div className="aspect-[4/3] overflow-hidden rounded-xl bg-white">
                        {plan.image_url && <img loading="lazy" decoding="async" src={plan.image_url} alt="" className="h-full w-full object-contain" />}
                    </div>
                    <div className="min-w-0">
                        <h3 className="truncate text-lg font-semibold text-white group-hover:text-rose-100">{plan.title}</h3>
                        <p className="text-sm text-white/50">{`${plan.rooms.length} room${plan.rooms.length === 1 ? '' : 's'}`}</p>
                    </div>
                </Link>
            ))}
        </div>
    );
}

/** Floor plans: the switcher's project's plans, or every project's, project by project. */
export default function FloorPlansIndex({ plans = [], projects = [], drawings = [] }) {
    const [activeId] = useActiveProjectId();
    const [adding, setAdding] = useState(false);
    const project = projects.find((p) => String(p.id) === String(activeId)) ?? null;
    const { canEdit } = useRole(project?.id);
    const writable = editableProjects(projects);
    const canAdd = project ? canEdit : writable.length > 0;
    const shown = useMemo(() => (project ? plans.filter((p) => p.project_id === project.id) : plans), [plans, project]);

    return (
        <AuthenticatedLayout>
            <Head title={project ? `${project.name} · Floor plans` : 'Floor plans'} />

            <DashboardPage
                hero={{
                    title: 'Floor plans',
                    subtitle: project
                        ? `The plans of ${project.name}: each room is one of its zones, coloured by how far it is`
                        : 'Your projects\' plans: each room is one of the project\'s zones, coloured by how far it is',
                    breadcrumbs: [...rootBreadcrumbs(), { label: 'Floor plans' }],
                }}
                toolbar={{ actions: canAdd ? [{ id: 'add', label: 'Add Plan', icon: 'fa-plus', onClick: () => setAdding(true), variant: 'primary' }] : [] }}
            >
                {shown.length === 0 ? (
                    <EmptyState
                        icon="fa-map"
                        title="No floor plans yet"
                        message="Add the plan as a PDF or a photo of the paper drawing. Its rooms become the project's zones, coloured by how far each one is."
                        action={canAdd ? { label: 'Add Plan', onClick: () => setAdding(true) } : undefined}
                    />
                ) : project ? (
                    <PlanGrid plans={shown} />
                ) : (
                    <div className="space-y-8">
                        {projects.map((p) => ({ project: p, plans: shown.filter((plan) => plan.project_id === p.id) })).filter((g) => g.plans.length > 0).map(({ project: p, plans: own }) => (
                            <section key={p.id}>
                                <h2 className="mb-4 flex items-center gap-2 text-lg font-bold text-white">
                                    <i aria-hidden="true" className="fas fa-diagram-project text-sm text-rose-300" />
                                    {p.name}
                                </h2>
                                <PlanGrid plans={own} />
                            </section>
                        ))}
                    </div>
                )}
            </DashboardPage>

            <AddPlanModal show={adding} onClose={() => setAdding(false)} projects={writable} drawings={drawings} projectId={project?.id ?? null} />
        </AuthenticatedLayout>
    );
}
