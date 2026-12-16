<?php

namespace App\Providers;

use App\Email\EmailGateway;
use App\Email\LaravelMailGateway;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Porta de e-mail (ADR-020): por enquanto, o Mail do Laravel com o mailer
        // de MAIL_MAILER (Mailpit no local, log no Render). Um provedor que o
        // Laravel não conheça entra aqui, com outro adaptador.
        $this->app->singleton(EmailGateway::class, fn () => new LaravelMailGateway);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Limitadores nomeados: o "throttle:N,M" anônimo usa a mesma chave (IP)
        // em todas as rotas, e aí cadastro e login gastariam a mesma cota
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)->by('login|'.self::clientIp($request)));
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(10)->by('register|'.self::clientIp($request)));
        RateLimiter::for('public-share', fn (Request $request) => Limit::perMinute(30)->by('public-share|'.self::clientIp($request)));
        RateLimiter::for('account', fn (Request $request) => Limit::perMinute(5)->by('account|'.$request->user()?->id));
        // Código de e-mail (ADR-026): poucos envios por hora, e as tentativas
        // de acertar o código contadas por pessoa, além das 5 por código
        RateLimiter::for('email-code', fn (Request $request) => Limit::perHour(6)->by('email-code|'.$request->user()?->id));
        RateLimiter::for('email-confirm', fn (Request $request) => Limit::perMinute(10)->by('email-confirm|'.$request->user()?->id));
        // Convites (ADR-026): quem convida em massa e quem tenta adivinhar o token
        RateLimiter::for('invites', fn (Request $request) => Limit::perHour(30)->by('invites|'.$request->user()?->id));
        RateLimiter::for('invite-lookup', fn (Request $request) => Limit::perMinute(30)->by('invite-lookup|'.self::clientIp($request)));
        // Exportar projeto (ADR-029): o arquivo é montado na hora
        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute(10)->by('exports|'.$request->user()?->id));
        // Conversa (ADR-028): escrever e editar, por pessoa
        RateLimiter::for('messages', fn (Request $request) => Limit::perMinute(30)->by('messages|'.$request->user()?->id));
        RateLimiter::for('invite-accept', fn (Request $request) => Limit::perMinute(10)->by('invite-accept|'.$request->user()?->id));
        // Terminal (ADR-030): abrir pedidos de login e perguntar se já pode
        // entrar, por IP (o terminal pergunta a cada 5 s por 10 min); conferir
        // e aprovar o código, por pessoa, contra quem tenta adivinhá-lo
        RateLimiter::for('terminal-start', fn (Request $request) => Limit::perHour(20)->by('terminal-start|'.self::clientIp($request)));
        RateLimiter::for('terminal-poll', fn (Request $request) => Limit::perMinute(30)->by('terminal-poll|'.self::clientIp($request)));
        RateLimiter::for('terminal-approve', fn (Request $request) => Limit::perMinute(20)->by('terminal-approve|'.$request->user()?->id));
    }

    /**
     * IP do usuário. Vindo pelo proxy do front, o IP real chega em
     * X-Rumo-Client-Ip — aceito só junto do segredo compartilhado, senão
     * qualquer um forjaria o header para escapar do rate limit.
     */
    public static function clientIp(Request $request): string
    {
        $secret = config('services.front_proxy.secret');
        $forwarded = $request->header('X-Rumo-Client-Ip');

        if ($secret && $forwarded
            && hash_equals($secret, (string) $request->header('X-Rumo-Proxy-Secret'))
            && filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return $forwarded;
        }

        return $request->ip();
    }
}
