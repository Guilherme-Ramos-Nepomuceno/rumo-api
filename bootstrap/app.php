<?php

use App\Http\Middleware\AllowsTerminal;
use App\Http\Middleware\FromFront;
use App\Http\Middleware\JwtAuthenticate;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'jwt.auth' => JwtAuthenticate::class,
            // Rota que o token do terminal pode chamar (ADR-030)
            'terminal' => AllowsTerminal::class,
            // Rota só do navegador: exige o segredo do proxy do front (ADR-001)
            'front' => FromFront::class,
        ]);
        // Quem chama direto é recusado antes de contar no limite por IP
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: FromFront::class,
        );
        // Sem isto o Laravel roda o throttle antes do jwt.auth: os limitadores
        // por usuário ("account") não teriam usuário e virariam um limite
        // único compartilhado por todo mundo
        $middleware->prependToPriorityList(
            before: ThrottleRequests::class,
            prepend: JwtAuthenticate::class,
        );
        $middleware->redirectGuestsTo(fn () => null);
        // Atrás do balanceador do Render: TRUSTED_PROXIES=* faz o $request->ip()
        // usar o X-Forwarded-For. O Render acrescenta a esse header sem limpar o
        // que o cliente mandou, então o $request->ip() pode ser forjado por quem
        // chama a API direto: limite que importa usa o IP do proxy do front
        // (rotas com `front`) ou a pessoa logada, nunca só o $request->ip().
        if ($trustedProxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $trustedProxies);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);
    })->create();
