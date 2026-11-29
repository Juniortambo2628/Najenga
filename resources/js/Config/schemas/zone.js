import { field } from '@/Config/fieldBuilder';

/** The chosen project's zones, as select options. */
export function zoneOptions(zones = [], projectId) {
    return zones
        .filter((zone) => projectId && String(zone.project_id) === String(projectId))
        .map((zone) => ({ value: zone.id, label: zone.name }));
}

/**
 * The Zone field of a record's form (milestone, expense, photo, document): the
 * chosen project's zones, cleared when the project changes, and left out while
 * that project has none.
 */
export const zoneField = (zones = []) =>
    field('zone_id')
        .select()
        .label('Zone')
        .placeholder('No zone')
        .optionsFrom((data) => zoneOptions(zones, data.project_id))
        .resetWith('project_id')
        .hideWhenEmpty();
