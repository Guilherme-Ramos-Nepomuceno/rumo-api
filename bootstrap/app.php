<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'jwt.auth' => \App\Http\Middleware\JwtAuthenticate::class,
        ]);
        // Sem isto o Laravel roda o throttle antes do jwt.auth: os limitadores
        // por usuário ("account") não teriam usuário e virariam um limite
        // único compartilhado por todo mundo
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\ThrottleRequests::class,
            prepend: \App\Http\Middleware\JwtAuthenticate::class,
        );
        $middleware->redirectGuestsTo(fn () => null);
        // Atrás do balanceador do Render: TRUSTED_PROXIES=* faz o $request->ip()
        // usar o X-Forwarded-For que ele preenche. Não ligar sem um proxy na
        // frente que reescreva esse header — o cliente poderia forjar o IP.
        if ($trustedProxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $trustedProxies);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);
    })->create();
