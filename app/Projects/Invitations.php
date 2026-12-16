<?php

namespace App\Projects;

use App\Email\EmailGateway;
use App\Email\OutgoingEmail;
use App\Models\Project;
use App\Models\ProjectInvite;
use App\Models\ProjectMember;
use App\Models\User;
use App\Notices\Notifier;
use App\Work\Deliveries;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Convites para um projeto (ADR-026). O convite é preso a um e-mail: só
 * aceita quem está logado com ele e já o confirmou por código, porque o link
 * pode ter sido encaminhado. O token sai uma vez, no e-mail e na resposta de
 * quem convidou; no banco fica só o hash. Vence em 7 dias e vale uma vez.
 */
final class Invitations
{
    public const TTL_DAYS = 7;

    public function __construct(private readonly EmailGateway $emails) {}

    /**
     * Convida um e-mail. Um convite pendente para o mesmo e-mail no mesmo
     * projeto é trocado pelo novo, para só o link mais recente valer.
     *
     * @return array{invite: ProjectInvite, link: string}
     */
    public function invite(Project $project, User $inviter, string $email, string $role, bool $fullHistory): array
    {
        $email = mb_strtolower(trim($email));
        $token = bin2hex(random_bytes(24));

        $invite = DB::transaction(function () use ($project, $inviter, $email, $role, $fullHistory, $token) {
            $project->invites()->pending()->where('email', $email)->update(['canceled_at' => now()]);

            return $project->invites()->create([
                'email' => $email,
                'invited_by' => $inviter->id,
                'role' => $role,
                'full_history' => $fullHistory,
                'token_hash' => ProjectInvite::hashToken($token),
                'expires_at' => now()->addDays(self::TTL_DAYS),
            ]);
        });

        $link = self::link($token);
        $this->sendEmail($invite, $project, $inviter, $link);

        // Quem já tem conta confirmada com o e-mail também vê no sino
        $invited = User::whereRaw('LOWER(email) = ?', [$email])->whereNotNull('email_verified_at')->first();
        if ($invited) {
            Notifier::notify($invited, 'convite', "{$inviter->name} convidou você para o projeto {$project->title}.", '/avisos');
        }

        return ['invite' => $invite, 'link' => $link];
    }

    /**
     * Manda o convite de novo, com um link novo: o anterior para de valer.
     *
     * @return array{invite: ProjectInvite, link: string}
     */
    public function resend(ProjectInvite $invite, User $by): array
    {
        $project = $invite->project;

        return $this->invite($project, $by, $invite->email, $invite->role, $invite->full_history);
    }

    /** O convite pelo token do link, em qualquer situação (ou null se não existe). */
    public static function findByToken(string $token): ?ProjectInvite
    {
        return ProjectInvite::with(['project:id,title', 'inviter:id,name'])
            ->where('token_hash', ProjectInvite::hashToken($token))
            ->first();
    }

    /**
     * Os convites pendentes para o e-mail da pessoa, se ela já o confirmou.
     *
     * @return Collection<int, ProjectInvite>
     */
    public static function pendingFor(User $user): Collection
    {
        if ($user->email_verified_at === null) {
            return collect();
        }

        return ProjectInvite::pending()
            ->with(['project:id,title', 'inviter:id,name'])
            ->where('email', mb_strtolower($user->email))
            ->latest()
            ->get()
            ->toBase();
    }

    /**
     * Aceita o convite: a pessoa entra no projeto com o papel do convite e vê
     * a conversa desde o começo ou só a partir de agora. Quem já está no
     * projeto só sobe para dono, se o convite for de dono; nunca desce.
     */
    public function accept(ProjectInvite $invite, User $user): Project
    {
        $this->ensureFor($invite, $user);

        $project = DB::transaction(function () use ($invite, $user) {
            $locked = ProjectInvite::whereKey($invite->id)->lockForUpdate()->firstOrFail();
            $this->ensurePending($locked);

            $member = ProjectMember::firstOrNew(['project_id' => $locked->project_id, 'user_id' => $user->id]);
            if (! $member->exists) {
                $member->role = $locked->role;
                $member->sees_messages_since = $locked->full_history ? null : now();
            } elseif ($locked->role === ProjectMember::OWNER) {
                $member->role = ProjectMember::OWNER;
            }
            $member->save();

            $locked->forceFill(['accepted_at' => now()])->save();
            // Tarefas mandadas para este e-mail esperavam a pessoa entrar (ADR-027)
            Deliveries::bindInvite($locked->project, $user);

            return $locked->project;
        });

        $inviter = $invite->inviter;
        if ($inviter && $inviter->id !== $user->id) {
            Notifier::notify($inviter, 'convite_aceito', "{$user->name} entrou no projeto {$project->title}.", "/projetos/{$project->id}");
        }

        return $project;
    }

    public function decline(ProjectInvite $invite, User $user): void
    {
        $this->ensureFor($invite, $user);
        $this->ensurePending($invite);
        $invite->forceFill(['declined_at' => now()])->save();
    }

    public static function link(string $token): string
    {
        return config('app.front_url').'/convite/'.$token;
    }

    /** Só quem está logado com o e-mail do convite, e já o confirmou, aceita. */
    private function ensureFor(ProjectInvite $invite, User $user): void
    {
        if (mb_strtolower($user->email) !== $invite->email) {
            throw new HttpException(403, 'Este convite é para outro e-mail.');
        }
        if ($user->email_verified_at === null) {
            throw new HttpException(403, 'Confirme seu e-mail para aceitar o convite.');
        }
    }

    private function ensurePending(ProjectInvite $invite): void
    {
        $message = match ($invite->state()) {
            ProjectInvite::EXPIRED => 'Este convite venceu. Peça outro a quem convidou.',
            ProjectInvite::ACCEPTED => 'Este convite já foi usado.',
            ProjectInvite::CANCELED => 'Este convite foi cancelado.',
            ProjectInvite::DECLINED => 'Este convite foi recusado.',
            default => null,
        };

        if ($message !== null) {
            throw new HttpException(410, $message);
        }
    }

    private function sendEmail(ProjectInvite $invite, Project $project, User $inviter, string $link): void
    {
        $this->emails->send(new OutgoingEmail(
            to: $invite->email,
            subject: Str::limit("{$inviter->name} convidou você para {$project->title}", 120),
            view: 'convite',
            data: [
                'inviter' => $inviter->name,
                'project' => $project->title,
                'link' => $link,
                'days' => self::TTL_DAYS,
                'owner' => $invite->role === ProjectMember::OWNER,
            ],
            kind: 'convite',
        ));
    }
}
