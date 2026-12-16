<?php

namespace App\Policies;

use App\Access\WorkAccess;
use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Projeto (ADR-026): quem não está nele recebe 404 em toda rota (ADR-025). O
 * membro vê e edita; mudar o status e excluir é dos donos.
 */
class ProjectPolicy
{
    public function view(User $user, Project $project): Response
    {
        return WorkAccess::canSeeProject($user, $project) ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, Project $project): Response
    {
        return $this->view($user, $project);
    }

    /** Concluir, arquivar, reativar e excluir. */
    public function manage(User $user, Project $project): Response
    {
        if (! WorkAccess::canSeeProject($user, $project)) {
            return Response::denyAsNotFound();
        }

        return WorkAccess::ownsProject($user, $project)
            ? Response::allow()
            : Response::deny('Só um dono do projeto pode fazer isso.');
    }

    public function delete(User $user, Project $project): Response
    {
        return $this->manage($user, $project);
    }
}
