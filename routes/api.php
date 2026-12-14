<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CounterController;
use App\Http\Controllers\Api\V1\DeliveryController;
use App\Http\Controllers\Api\V1\EnergyController;
use App\Http\Controllers\Api\V1\FocusAreaController;
use App\Http\Controllers\Api\V1\HabitCheckinController;
use App\Http\Controllers\Api\V1\HabitController;
use App\Http\Controllers\Api\V1\InviteController;
use App\Http\Controllers\Api\V1\LlmSettingsController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\NoticeController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectExportController;
use App\Http\Controllers\Api\V1\ProjectInviteController;
use App\Http\Controllers\Api\V1\ProjectMemberController;
use App\Http\Controllers\Api\V1\PublicShareController;
use App\Http\Controllers\Api\V1\RatingController;
use App\Http\Controllers\Api\V1\ShareLinkController;
use App\Http\Controllers\Api\V1\StatsController;
use App\Http\Controllers\Api\V1\StreakController;
use App\Http\Controllers\Api\V1\SubtaskController;
use App\Http\Controllers\Api\V1\TaskBreakdownController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TaskFinderController;
use App\Http\Controllers\Api\V1\TaskWorkController;
use App\Http\Controllers\Api\V1\TerminalLoginController;
use App\Http\Controllers\Api\V1\TerminalTokenController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // Auth Routes — limitadas por IP contra força bruta e criação de contas em massa
    // (limitadores definidos no AppServiceProvider). `front`: só pelo proxy do
    // front, que garante o IP; quem chama a API direto forjaria o IP e escaparia
    // do limite
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware(['front', 'throttle:register']);
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware(['front', 'throttle:login']);

    // Link público de compartilhamento (ADR-012): sem login, o token é a chave.
    // Limite por IP contra quem tenta adivinhar tokens
    Route::get('/public/shares/{token}', [PublicShareController::class, 'show'])
        ->where('token', '[0-9a-f]{32}')
        ->middleware(['front', 'throttle:public-share']);

    // Convite (ADR-026): o que o link mostra a quem ainda não entrou. O token
    // vai no corpo, nunca na URL (ADR-022)
    Route::post('/public/invites/lookup', [InviteController::class, 'preview'])->middleware(['front', 'throttle:invite-lookup']);

    // rumo login (ADR-030): o terminal abre o pedido e pergunta se já pode
    // entrar. Sem login; o segredo do pedido vai no corpo. O terminal chama a
    // API direto, então o IP aqui pode ser forjado: o limite só segura o volume
    Route::post('/terminal/login', [TerminalLoginController::class, 'start'])->middleware('throttle:terminal-start');
    Route::post('/terminal/login/poll', [TerminalLoginController::class, 'poll'])->middleware('throttle:terminal-poll');

    // Protected Routes
    Route::middleware(['jwt.auth'])->group(function () {
        // O token do terminal (ADR-030) só chama as rotas com a marca `terminal`;
        // as outras o recusam com 403. Só leitura: só os GET delas
        Route::get('/auth/me', [AuthController::class, 'me'])->middleware('terminal');
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);

        // E-mail confirmado por código (ADR-026): pedir o código e conferir
        Route::post('/auth/email/code', [AuthController::class, 'sendEmailCode'])->middleware('throttle:email-code');
        Route::post('/auth/email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:email-confirm');

        // Conta: o que pede a senha atual tem limite próprio, contra adivinhação
        // da senha a partir de uma sessão roubada
        Route::get('/account/export', [AccountController::class, 'export']);
        Route::post('/account/email/confirm', [AccountController::class, 'confirmEmailChange'])->middleware('throttle:email-confirm');
        Route::middleware('throttle:account')->group(function () {
            Route::patch('/account', [AccountController::class, 'update']);
            // Trocar o e-mail: a senha atual e um código no e-mail novo (ADR-026)
            Route::post('/account/email', [AccountController::class, 'requestEmailChange'])->middleware('throttle:email-code');
            Route::put('/account/password', [AccountController::class, 'updatePassword']);
            Route::delete('/account', [AccountController::class, 'destroy']);
        });

        // Tasks
        Route::get('/tasks', [TaskController::class, 'index'])->middleware('terminal');
        // Achar a tarefa pelo título e a que está com a pessoa (antes de /tasks/{task})
        Route::get('/tasks/search', [TaskFinderController::class, 'search'])->middleware('terminal');
        Route::get('/tasks/holding', [TaskFinderController::class, 'holding'])->middleware('terminal');
        Route::get('/tasks/history', [TaskController::class, 'history']);
        Route::post('/tasks', [TaskController::class, 'store']);
        Route::delete('/tasks', [TaskController::class, 'clear']);
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->middleware('terminal');
        Route::put('/tasks/{task}', [TaskController::class, 'update']);
        Route::delete('/tasks/{task}', [TaskController::class, 'destroy']);

        Route::patch('/tasks/reorder', [TaskController::class, 'reorder']);
        Route::post('/tasks/{task}/complete', [TaskController::class, 'complete'])->middleware('terminal');

        // Fazer junto (ADR-027): o bastão é o play, e o tempo vem das sessões
        Route::middleware('terminal')->group(function () {
            Route::post('/tasks/{task}/play', [TaskWorkController::class, 'play']);
            Route::post('/tasks/{task}/pause', [TaskWorkController::class, 'pause']);
            Route::get('/tasks/{task}/work', [TaskWorkController::class, 'work']);
        });

        // Enviar a tarefa para alguém do projeto e as Recebidas de quem recebe.
        // Um e-mail de fora vira convite: mesmo limite dos convites
        Route::post('/tasks/{task}/deliveries', [DeliveryController::class, 'store'])->middleware('throttle:invites');
        Route::get('/deliveries', [DeliveryController::class, 'index']);
        Route::post('/deliveries/{delivery}/accept', [DeliveryController::class, 'accept'])->whereUuid('delivery');
        Route::post('/deliveries/{delivery}/decline', [DeliveryController::class, 'decline'])->whereUuid('delivery');

        // Stats
        Route::get('/stats/activity', [StatsController::class, 'activity']);
        Route::get('/stats/estimation-patterns', [StatsController::class, 'estimationPatterns']);
        // Revisão da semana ou do mês, com o que era a Performance (ADR-016)
        Route::get('/stats/review', [StatsController::class, 'review']);
        Route::get('/stats/streak', [StreakController::class, 'show']);

        // Subtasks
        Route::patch('/subtasks/{subtask}/tick', [SubtaskController::class, 'tick'])->middleware('terminal');

        // Projetos (ADR-025): a tarefa entra no projeto pelo project_id dela.
        // Quem vê e quem mexe: WorkAccess, pelas policies (ADR-026)
        Route::apiResource('projects', ProjectController::class)->only(['index', 'show'])->middleware('terminal');
        Route::apiResource('projects', ProjectController::class)->only(['store', 'update', 'destroy']);

        // Membros e convites do projeto (ADR-026)
        Route::scopeBindings()->group(function () {
            Route::get('/projects/{project}/members', [ProjectMemberController::class, 'index']);
            Route::patch('/projects/{project}/members/{member}', [ProjectMemberController::class, 'update']);
            Route::delete('/projects/{project}/members/{member}', [ProjectMemberController::class, 'destroy']);
            Route::post('/projects/{project}/invites', [ProjectInviteController::class, 'store'])->middleware('throttle:invites');
            Route::post('/projects/{project}/invites/{invite}/resend', [ProjectInviteController::class, 'resend'])->middleware('throttle:invites');
            Route::delete('/projects/{project}/invites/{invite}', [ProjectInviteController::class, 'destroy']);
        });

        // O lado de quem foi convidado: pelo link (token no corpo) ou pelos avisos
        Route::get('/invites', [InviteController::class, 'mine']);
        Route::post('/invites/lookup', [InviteController::class, 'lookup'])->middleware('throttle:invite-lookup');
        Route::post('/invites/accept', [InviteController::class, 'acceptByToken'])->middleware('throttle:invite-accept');
        Route::post('/invites/{invite}/accept', [InviteController::class, 'accept'])->whereUuid('invite')->middleware('throttle:invite-accept');
        Route::post('/invites/{invite}/decline', [InviteController::class, 'decline'])->whereUuid('invite');

        // Conversa do projeto e da tarefa (ADR-028): quem entrou "só a partir
        // de agora" não recebe mensagem de antes, em nenhuma rota
        Route::get('/projects/{project}/messages', [MessageController::class, 'projectIndex'])->middleware('terminal');
        Route::post('/projects/{project}/messages', [MessageController::class, 'store'])->middleware(['throttle:messages', 'terminal']);
        Route::post('/projects/{project}/messages/read', [MessageController::class, 'readProject']);
        Route::get('/projects/{project}/decisions', [MessageController::class, 'decisions'])->middleware('terminal');

        // Exportar o projeto para Word ou Markdown (ADR-029)
        Route::get('/projects/{project}/export', [ProjectExportController::class, 'show'])->middleware(['throttle:exports', 'terminal']);
        Route::get('/tasks/{task}/messages', [MessageController::class, 'taskIndex'])->middleware('terminal');
        Route::post('/tasks/{task}/messages/read', [MessageController::class, 'readTask']);
        Route::patch('/messages/{message}', [MessageController::class, 'update'])->whereUuid('message')->middleware('throttle:messages');
        Route::delete('/messages/{message}', [MessageController::class, 'destroy'])->whereUuid('message');
        Route::put('/messages/{message}/decision', [MessageController::class, 'decision'])->whereUuid('message');
        Route::post('/messages/{message}/task', [MessageController::class, 'toTask'])->whereUuid('message');

        // Terminal (ADR-030): aprovar o rumo login no navegador e os tokens em
        // Configurações > Terminal. O terminal só revoga o próprio token
        Route::middleware('throttle:terminal-approve')->group(function () {
            Route::post('/terminal/logins/lookup', [TerminalLoginController::class, 'lookup']);
            Route::post('/terminal/logins/approve', [TerminalLoginController::class, 'approve']);
            Route::post('/terminal/logins/deny', [TerminalLoginController::class, 'deny']);
        });
        Route::get('/terminal/tokens', [TerminalTokenController::class, 'index']);
        Route::delete('/terminal/tokens/{token}', [TerminalTokenController::class, 'destroy'])->whereUuid('token');
        Route::delete('/terminal/session', [TerminalTokenController::class, 'logout'])->middleware('terminal')->name('terminal.logout');

        // Avisos do sino (ADR-026)
        Route::get('/notices', [NoticeController::class, 'index']);
        Route::post('/notices/read', [NoticeController::class, 'readAll']);
        Route::get('/settings/notices', [NoticeController::class, 'settings']);
        Route::put('/settings/notices', [NoticeController::class, 'updateSettings']);

        // Categories
        Route::get('/categories', [CategoryController::class, 'index']);
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::patch('/categories/{category}', [CategoryController::class, 'update']);
        Route::post('/categories/{category}/merge', [CategoryController::class, 'merge']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

        // Hábitos sem funil (ADR-016): ativo ou pausado, e o check-in do dia
        Route::apiResource('habits', HabitController::class);
        Route::get('/habits/{habit}/checkins', [HabitCheckinController::class, 'index']);
        Route::post('/habits/{habit}/checkins', [HabitCheckinController::class, 'store']);

        // Energia do dia: uma pergunta, três respostas (ADR-016)
        Route::get('/energy', [EnergyController::class, 'index']);
        Route::put('/energy', [EnergyController::class, 'update']);

        // Decomposição de tarefa (fase 4)
        Route::post('/tasks/breakdown', TaskBreakdownController::class);

        // Chave e modelo do LLM, escolhidos pela própria pessoa
        Route::get('/settings/llm', [LlmSettingsController::class, 'show']);
        Route::put('/settings/llm', [LlmSettingsController::class, 'update']);

        // Avaliação ao concluir: quais notas a pessoa dá (ADR-019; ADR-016)
        Route::get('/settings/rating', [RatingController::class, 'preference']);
        Route::put('/settings/rating', [RatingController::class, 'updatePreference']);
        Route::get('/settings/streak', [StreakController::class, 'settings']);
        Route::put('/settings/streak', [StreakController::class, 'updateSettings']);

        // Áreas de foco (ADR-009)
        Route::get('/focus-areas', [FocusAreaController::class, 'show']);
        Route::put('/focus-areas', [FocusAreaController::class, 'update']);

        // Contadores no Início: água, leitura e personalizados (ADR-013)
        Route::get('/counters', [CounterController::class, 'index']);
        Route::post('/counters', [CounterController::class, 'store']);
        Route::patch('/counters/{counter}', [CounterController::class, 'update']);
        Route::delete('/counters/{counter}', [CounterController::class, 'destroy']);
        Route::post('/counters/{counter}/entries', [CounterController::class, 'addEntry']);

        // Links públicos da própria pessoa (ADR-012)
        Route::get('/share-links', [ShareLinkController::class, 'show']);
        Route::post('/share-links', [ShareLinkController::class, 'store']);
        Route::delete('/share-links/{shareLink}', [ShareLinkController::class, 'destroy']);
    });
});
