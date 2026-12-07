<?php

namespace App\Console\Commands;

use App\Email\EmailGateway;
use App\Email\OutgoingEmail;
use App\Models\Notice;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Resumo diário dos avisos por e-mail (ADR-026): um e-mail por pessoa, com os
 * avisos que ela ainda não viu e que ainda não foram por e-mail. Só para
 * e-mail confirmado e para quem não desligou o resumo. Agendado em
 * routes/console.php.
 */
class SendNoticeDigest extends Command
{
    private const MAX_LISTED = 10;

    protected $signature = 'rumo:resumo-avisos';

    protected $description = 'Manda a cada pessoa o resumo dos avisos que ela ainda não viu';

    public function handle(EmailGateway $emails): int
    {
        $sent = 0;

        User::query()
            ->whereNotNull('email_verified_at')
            ->where('notice_digest', true)
            ->whereExists(fn ($q) => $q->from('notices')
                ->whereColumn('notices.user_id', 'users.id')
                ->whereNull('read_at')
                ->whereNull('emailed_at'))
            ->orderBy('id')
            ->each(function (User $user) use ($emails, &$sent) {
                $notices = Notice::where('user_id', $user->id)->whereNull('read_at')->whereNull('emailed_at')->latest()->get();
                if ($notices->isEmpty()) {
                    return;
                }

                $emails->send(new OutgoingEmail(
                    to: $user->email,
                    subject: $notices->count() === 1 ? 'Você tem 1 aviso no Rumo' : "Você tem {$notices->count()} avisos no Rumo",
                    view: 'resumo-avisos',
                    data: [
                        'name' => $user->name,
                        'texts' => $notices->take(self::MAX_LISTED)->pluck('text')->all(),
                        'more' => max(0, $notices->count() - self::MAX_LISTED),
                        'link' => config('app.front_url').'/avisos',
                    ],
                    kind: 'resumo-avisos',
                ));

                Notice::whereIn('id', $notices->pluck('id'))->update(['emailed_at' => now()]);
                $sent++;
            });

        $this->info("Resumos enviados: {$sent}.");

        return self::SUCCESS;
    }
}
