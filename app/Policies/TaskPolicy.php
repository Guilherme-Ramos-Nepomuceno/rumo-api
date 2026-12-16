<?php

namespace App\Policies;

use App\Access\WorkAccess;
use App\Models\Task;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Tarefa (ADR-026): quem está fora dela recebe 404, nunca 403, para a API não
 * confirmar que a tarefa existe. A regra mora em WorkAccess.
 */
class TaskPolicy
{
    public function view(User $user, Task $task): Response
    {
        return WorkAccess::canSeeTask($user, $task) ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, Task $task): Response
    {
        return $this->view($user, $task);
    }

    /** Tirar do projeto: quem vê, mas não criou a tarefa nem é dono do projeto, recebe 403. */
    public function move(User $user, Task $task): Response
    {
        if (! WorkAccess::canSeeTask($user, $task)) {
            return Response::denyAsNotFound();
        }

        return WorkAccess::canMoveTask($user, $task)
            ? Response::allow()
            : Response::deny('Só quem criou a tarefa ou um dono do projeto pode tirá-la do projeto.');
    }

    /** Quem vê, mas não criou a tarefa nem é dono do projeto, recebe 403. */
    public function delete(User $user, Task $task): Response
    {
        if (! WorkAccess::canSeeTask($user, $task)) {
            return Response::denyAsNotFound();
        }

        return WorkAccess::canDeleteTask($user, $task)
            ? Response::allow()
            : Response::deny('Só quem criou a tarefa ou um dono do projeto pode excluí-la.');
    }
}
