<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;
use App\Traits\BelongsToProjectPolicy;

/**
 * Everyone on the project sees its to-dos and can comment on them; editors
 * and owners add, change and delete them. Whoever a to-do is assigned to may
 * tick it off, even with view-only access.
 */
class TaskPolicy
{
    use BelongsToProjectPolicy;

    public function complete(User $user, Task $task): bool
    {
        return $this->update($user, $task)
            || ($this->view($user, $task) && (int) $task->assignee_id === (int) $user->id);
    }
}
