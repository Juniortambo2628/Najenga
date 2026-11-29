import { useEffect } from 'react';
import { useForm } from '@inertiajs/react';
import Modal from '@/Components/Modal';
import Button from '@/Components/Button';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import TextInput from '@/Components/TextInput';
import TextArea from '@/Components/TextArea';
import SelectInput from '@/Components/SelectInput';

/**
 * Add a zone to a project, or change one (`zone`). Without a project picked
 * in the switcher, adding asks which project (`projects`: the editable ones).
 */
export default function ZoneFormModal({ show, onClose, zone = null, projectId = null, projects = [], currency }) {
    const { data, setData, post, patch, processing, errors, reset, clearErrors } = useForm({
        project_id: '',
        name: '',
        budget: '',
        description: '',
    });

    useEffect(() => {
        if (!show) return;
        clearErrors();
        setData({
            project_id: zone?.project_id ?? projectId ?? (projects.length === 1 ? projects[0].id : ''),
            name: zone?.name ?? '',
            budget: zone?.budget ?? '',
            description: zone?.description ?? '',
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps -- reset each time it opens
    }, [show]);

    const close = () => {
        onClose();
        reset();
    };

    const submit = (e) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: close };
        if (zone) patch(route('zones.update', zone.id), options);
        else post(route('zones.store'), options);
    };

    const askProject = !zone && !projectId;

    return (
        <Modal show={show} onClose={close} maxWidth="md">
            <div className="p-8">
                <h2 className="text-xl font-bold text-white mb-6">{zone ? `Edit ${zone.name}` : 'Add a zone'}</h2>
                <form onSubmit={submit} className="space-y-5">
                    {askProject && (
                        <div>
                            <InputLabel htmlFor="zone-project-id" value="Project" />
                            <SelectInput
                                id="zone-project-id"
                                aria-invalid={!!errors.project_id}
                                aria-describedby={errors.project_id ? 'zone-project-id-error' : undefined}
                                value={data.project_id}
                                onChange={(e) => setData('project_id', e.target.value)}
                                placeholder="Select a project"
                                className="mt-1 block w-full"
                            >
                                {projects.map((p) => (
                                    <option key={p.id} value={p.id}>{p.name}</option>
                                ))}
                            </SelectInput>
                            <InputError id="zone-project-id-error" message={errors.project_id} className="mt-1" />
                        </div>
                    )}
                    <div>
                        <InputLabel htmlFor="zone-name" value="Name" />
                        <TextInput
                            id="zone-name"
                            aria-invalid={!!errors.name}
                            aria-describedby={errors.name ? 'zone-name-error' : undefined}
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            placeholder="Kitchen, Living room, Garden…"
                            className="mt-1 block w-full"
                            autoFocus
                        />
                        <InputError id="zone-name-error" message={errors.name} className="mt-1" />
                    </div>
                    <div>
                        <InputLabel htmlFor="zone-budget" value="Budget" />
                        <div className="flex gap-2 mt-1">
                            <TextInput
                                id="zone-budget"
                                type="number"
                                step="1"
                                min="0"
                                aria-invalid={!!errors.budget}
                                aria-describedby={errors.budget ? 'zone-budget-error' : 'zone-budget-hint'}
                                value={data.budget}
                                onChange={(e) => setData('budget', e.target.value)}
                                placeholder="Optional"
                                className="flex-1"
                            />
                            {currency && (
                                <span className="inline-flex items-center px-3 rounded-xl border border-white/10 bg-white/5 text-gray-400 text-sm">{currency}</span>
                            )}
                        </div>
                        <p id="zone-budget-hint" className="text-xs text-gray-400 mt-1">Expenses put in this zone count against it.</p>
                        <InputError id="zone-budget-error" message={errors.budget} className="mt-1" />
                    </div>
                    <div>
                        <InputLabel htmlFor="zone-description" value="Description" />
                        <TextArea
                            id="zone-description"
                            aria-invalid={!!errors.description}
                            aria-describedby={errors.description ? 'zone-description-error' : undefined}
                            value={data.description}
                            onChange={(e) => setData('description', e.target.value)}
                            rows={3}
                            placeholder="What this part of the project covers"
                            className="mt-1 block w-full"
                        />
                        <InputError id="zone-description-error" message={errors.description} className="mt-1" />
                    </div>
                    <div className="flex justify-end gap-3 pt-5 border-t border-white/10">
                        <Button variant="secondary" onClick={close} type="button">Cancel</Button>
                        <Button type="submit" disabled={processing}>
                            {processing ? 'Saving...' : zone ? 'Update Zone' : 'Add Zone'}
                        </Button>
                    </div>
                </form>
            </div>
        </Modal>
    );
}
