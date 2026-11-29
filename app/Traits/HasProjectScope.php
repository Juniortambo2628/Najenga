<?php

namespace App\Traits;

use App\Models\Project;
use App\Models\ProjectZone;
use App\Support\ProjectRole;

trait HasProjectScope
{
    /**
     * Projects the authenticated user can see (their own and those they are a
     * member of), each with the user's role in it.
     */
    protected function getClientProjects()
    {
        $user = auth()->user();
        $roles = Project::rolesFor($user);

        return Project::accessibleBy($user)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Project $project) => [
                'id' => $project->id,
                'name' => $project->name,
                'role' => $roles[$project->id] ?? null,
            ])
            ->values();
    }

    /**
     * The projects a create or edit form may file a record under: those
     * where the user is owner, manager or editor (not a viewer).
     */
    protected function getEditableProjects()
    {
        return $this->getClientProjects()
            ->filter(fn (array $project) => ProjectRole::canEdit($project['role']))
            ->values();
    }

    /**
     * The zones of the projects a form may file a record under, for its Zone
     * field (which lists the chosen project's).
     */
    protected function getEditableZones()
    {
        return ProjectZone::whereIn('project_id', $this->getEditableProjects()->pluck('id'))
            ->orderBy('position')
            ->orderBy('id')
            ->get(['id', 'project_id', 'name'])
            ->values();
    }
}
