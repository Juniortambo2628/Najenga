import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import SelectInput from '@/Components/SelectInput';
import { zoneOptions } from '@/Config/schemas/zone';

/**
 * The Zone field of the hand-written record forms (photo and document upload
 * and edit): the chosen project's zones, left out while it has none. The
 * schema forms use zoneField() for the same field.
 */
export default function ZoneSelect({ id, zones = [], projectId, value, onChange, error, disabled = false, name = 'zone_id' }) {
    const options = zoneOptions(zones, projectId);
    if (options.length === 0) return null;

    return (
        <div>
            <InputLabel htmlFor={id} value="Zone" />
            <SelectInput
                id={id}
                name={name}
                aria-invalid={!!error}
                aria-describedby={error ? `${id}-error` : undefined}
                value={value ?? ''}
                onChange={(e) => onChange(e.target.value)}
                placeholder="No zone"
                disabled={disabled}
                className="mt-1 block w-full"
            >
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </SelectInput>
            <InputError id={`${id}-error`} message={error} className="mt-2" />
        </div>
    );
}
