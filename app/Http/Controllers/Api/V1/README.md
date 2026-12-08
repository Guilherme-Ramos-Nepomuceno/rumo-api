# API V1 - Documentação Técnica

Este módulo contém os controladores responsáveis pela interface de comunicação REST do sistema Rumo.

## Autenticação

JWT em cookie HttpOnly (validade de 7 dias), revogado no logout. Login e cadastro têm rate limit por IP.

### Endpoints
- `POST /auth/register`: Criação de novo usuário. Com `invite_token` (o token do link do convite), o e-mail é o do convite e o que vier no pedido é ignorado (ADR-026).
- `POST /auth/login`: Autenticação e retorno de Bearer Token.
- `GET /auth/me`: Retorna os dados do usuário autenticado: `name`, `email` e `email_verified`.
- `POST /auth/email/code` e `POST /auth/email/verify` (`{ code }`): o código de 6 números que confirma o e-mail da conta (ADR-026). O cadastro já manda o primeiro.
- `POST /account/email` (`{ email, current_password }`) e `POST /account/email/confirm` (`{ code }`): trocar o e-mail; a conta só muda com o código que chegou no e-mail novo. `PATCH /account` só muda o nome.

### E-mail confirmado (ADR-026)

- Quem cria e confere o código é `App\Account\EmailConfirmation`: 6 números, 15 minutos, 5 tentativas por código, outro só depois de um minuto (o novo apaga o anterior). Limitadores por pessoa: `email-code` (6 envios por hora) e `email-confirm` (10 tentativas por minuto).
- No banco (`email_codes`) fica só o HMAC do código, um pendente por pessoa. O código nunca volta na resposta nem vai para o log.
- Nada fica bloqueado sem o e-mail confirmado, a não ser aceitar convite.

---

## Quem vê e quem mexe (ADR-026)

- `App\Access\WorkAccess` é a regra única: a tarefa sem projeto é de quem a criou; a tarefa num projeto é dos membros dele (`project_members`, papel `owner` ou `member`), e quem sai deixa lá as que criou. O projeto é dos membros. Excluir tarefa é de quem criou (ainda membro) ou de um dono do projeto; mudar o status, excluir o projeto e cuidar dos membros, só dos donos.
- As rotas usam a regra pelas policies (`TaskPolicy`, `ProjectPolicy`) e por `WorkAccess::tasks()`/`projects()`. Quem está fora recebe **404** em toda rota de tarefa, etapa e projeto; quem está dentro e não pode a ação recebe 403.
- Kanban, Histórico, Revisão, sequência e limpar usam `WorkAccess::personalTasks()`: o que está com a pessoa (`assignee_id`, ADR-027) e o que ela criou sem mandar para ninguém, sem o que ficou num projeto de onde ela saiu.
- Quem cria o projeto vira dono (`Project::created`). O projeto responde também `member_count` e `my_role` (o papel de quem pediu).

## Convites e membros (ADR-026)

- `GET /projects/{id}/members`: `{ my_role, members, invites }`. Todo membro vê quem está (nome, e-mail, papel, `sees_messages_since`) e os convites pendentes (sem o link).
- `POST /projects/{id}/invites` (`{ emails: [...], role?, full_history? }`, até 10): todo membro convida membro; só dono convida dono (403). Quem já está no projeto é recusado (422). Convidar de novo o mesmo e-mail cancela o convite anterior. A resposta traz o `link` de cada convite, a única vez que ele aparece; no banco fica só o hash do token. Vence em 7 dias.
- `POST /projects/{id}/invites/{convite}/resend` (link novo; o anterior para de valer) e `DELETE /projects/{id}/invites/{convite}` (cancela): de quem convidou ou de um dono.
- `PATCH /projects/{id}/members/{membro}` (`{ role }` ou `{ full_history: true }`): só donos. O projeto nunca fica sem dono (422), e o histórico da conversa só abre.
- `DELETE /projects/{id}/members/{membro}`: a si mesmo é sair (qualquer membro, menos o último dono ou quem está sozinho, 422); outra pessoa, só um dono remove, e ela recebe um aviso.
- O lado de quem foi convidado, com o token **no corpo**, nunca na URL (ADR-022): `POST /public/invites/lookup` (sem login: `state`, nome do projeto, quem convidou, e-mail com o meio escondido e `has_account`), `POST /invites/lookup` (logado: `for_you` e `email_verified`; para outro e-mail, nada do projeto) e `POST /invites/accept`. Aceitar pede estar logado com o e-mail do convite, já confirmado (403); convite vencido, usado, cancelado ou recusado responde 410.
- `GET /invites`: os convites pendentes para o e-mail confirmado da pessoa; `POST /invites/{id}/accept` e `POST /invites/{id}/decline`.
- `DELETE /account` é recusado (422) se a pessoa é a única dona de um projeto com mais gente. Ao excluir, o projeto em grupo que ela criou e as tarefas dela nele passam para o dono mais antigo que fica (`Membership::handOverBeforeDeletion`).

## Avisos (ADR-026)

- `GET /notices`: `{ data, unread_count }`, os 30 mais recentes da pessoa (`kind`, `text`, `link`, `read_at`, `created_at`). `POST /notices/read` marca todos como vistos (204).
- Quem cria é `App\Notices\Notifier::notify($pessoa, $tipo, $frase, $link)`; o link é sempre um caminho do app.
- Tipos: `convite` (para quem já tem conta confirmada com o e-mail convidado), `convite_aceito` (para quem convidou), `membro_removido`, `tarefa_recebida`, `tarefa_aceita`, `tarefa_recusada` (com o motivo), `bastao_tomado` e `bastao_liberado` (ADR-027) e `mencao` (ADR-028).
- Resumo diário por e-mail (`php artisan rumo:resumo-avisos`, agendado às 8h de Brasília em `routes/console.php`): um e-mail por pessoa com os avisos não vistos que ainda não foram por e-mail (`notices.emailed_at`), só para e-mail confirmado. `GET`/`PUT /settings/notices` (`{ digest }`) liga e desliga. Sem quem rode o agendador (no Render, um Cron Job com `php artisan schedule:run`), o resumo não sai.

## Bastão e sessões de trabalho (ADR-027)

- O tempo vem de `work_sessions` (quem, tarefa ou etapa, início e fim). `tasks.elapsed_time`, `tasks.active_started_at` e `subtasks.elapsed_time` são resumo, calculado por `App\Work\WorkTime::sync`; o `PUT /tasks/{id}` não aceita `elapsed_time` nem `active_started_at`. `logged_time` (segundos) é "meu tempo nesta tarefa", anotado à mão: troca as sessões de quem pediu por uma só.
- `POST /tasks/{id}/play` (`{ subtask_id?, take_over? }`): pega o bastão (da tarefa sem etapas, ou da etapa: a pedida, a em que a pessoa já está, senão a primeira aberta e livre) e abre a sessão. Com outra pessoa, **409** `{ message, holder: { name, since } }`. `take_over` é só para dono do projeto (403): fecha a sessão de quem estava e manda o aviso `bastao_tomado`.
- `POST /tasks/{id}/pause` (`{ release?, note? }`): fecha a sessão; sem `release`, o bastão fica com a pessoa; com `release`, fica livre, e a nota (até 500) vai para quem pegar depois.
- `PATCH /subtasks/{id}/tick`: fecha a etapa e a sessão nela, solta o bastão dela e, se a pessoa estava trabalhando, segue na próxima etapa livre. Etapa com o bastão de outra pessoa: 409.
- Mudar o status pelo `PUT` passa pela mesma regra (em andamento = play; pausada = pausar; pendente = parar). Concluir fecha todas as sessões e solta todos os bastões.
- A trava é no banco: `batons.key` é única e a troca de dono é condicional (`WHERE user_id IS NULL`). Testes de corrida em `tests/Feature/BatonTest.php`.
- `GET /tasks/{id}/work`: `{ people: [{ name, seconds, running, is_me }], total, can_take_over, delivery }`.
- `php artisan rumo:liberar-bastoes` (de hora em hora, em `routes/console.php`): bastão guardado e parado há 24 horas, em projeto com mais gente, fica livre, com o aviso `bastao_liberado`.
- `TaskResource` traz `assignee`, `shared` (o projeto tem mais de uma pessoa) e `batons` (`subtask_id`, `holder`, `since`, `running`, `is_me`, `note`).

## Tarefa enviada (ADR-027)

- `POST /tasks/{id}/deliveries` (`{ to_user_id? | email?, note? }`): só tarefa num projeto (422); manda quem criou, quem está com ela ou um dono (403). Para alguém de fora do projeto, por e-mail, vai um convite de membro e a resposta traz `invite_link`. Mandar de novo cancela a entrega pendente.
- `GET /deliveries`: as recebidas pendentes (`task`, `project`, `from`, `note`, `sent_at`). `POST /deliveries/{id}/accept` põe a tarefa com a pessoa (`assignee_id`); `POST /deliveries/{id}/decline` (`{ reason }`, obrigatório, até 280) avisa quem mandou. Entrega de outra pessoa: 404; já respondida: 410.
- Quem sai do projeto, ou a tarefa que sai dele, devolve a tarefa a quem criou e solta os bastões.

---

## Conversa (ADR-028)

Toda conversa é de um projeto ou de uma tarefa dele. Quem vê é `WorkAccess::messages()`: os membros, e cada um só o que foi escrito desde `sees_messages_since`. Vale para toda rota abaixo; quem não vê recebe 404.

- `GET /projects/{id}/messages` e `GET /tasks/{id}/messages`: `{ data, has_more, cursor }`, as 50 mais novas em ordem de tempo. `?before={id}` traz as 50 anteriores; `?since={cursor}` traz o que mudou (nova, editada, apagada, decisão) desde a última resposta. O cursor volta 10 segundos de propósito: o front junta pelo id.
- `POST /projects/{id}/messages` (`body` até 4.000, `task_id` de uma tarefa do projeto, `mentions` com ids de pessoas, `tasks` com ids de tarefas; limite `messages`, 30 por minuto). Só valem pessoas e tarefas do projeto; a menção gera o aviso `mencao`.
- `PATCH /messages/{id}` e `DELETE /messages/{id}`: só quem escreveu (403 para os outros membros). Apagar tira o texto, as marcas e a decisão.
- `PUT /messages/{id}/decision` (`decision` booleano), por qualquer membro; `GET /projects/{id}/decisions` lista as marcadas.
- `POST /messages/{id}/task`: a mensagem vira tarefa no projeto (título da primeira linha, texto na descrição, `source_message_id`); 201 ao criar, 200 com a mesma tarefa se já virou.
- `POST /projects/{id}/messages/read` e `POST /tasks/{id}/messages/read`: marca a conversa como lida. `unread_messages` sai em `GET /projects` e `GET /projects/{id}`.
- O trabalho vira linha (`kind` event) por `Conversations::event`, só em projeto com mais de uma pessoa: concluir, pegar e tomar o bastão, liberar (com a nota), liberação depois de 24 horas, enviar, aceitar e recusar tarefa.

## Exportar o projeto (ADR-029)

- `GET /projects/{id}/export?format=docx|md&conversation=0|1` (limite `exports`, 10 por minuto): o arquivo para baixar, com `Content-Disposition` e o nome `rumo-<projeto>-<data>`. Qualquer membro; 404 para quem está fora.
- O conteúdo sai de `App\Export\ProjectReport` (capa, resumo, tarefas por situação, decisões, marcos e, se pedido, a conversa) e é desenhado por `DocxWriter` (OpenXML à mão, sem biblioteca) ou `MarkdownWriter` (escapa o texto de quem escreveu).
- Só vai o que quem exporta vê: conversa e decisões por `WorkAccess::messages()`, a soma de tempo por pessoa só a dela, a dificuldade só se ela anota (`users.rate_difficulty`). Datas no fuso do `X-Timezone`; prazo é dia sem hora.
- `/account/export` leva também as mensagens que a pessoa escreveu (`messages`; apagada vai sem texto).

## Terminal (ADR-030)

O `rumo` (pacote `rumo-cli`) e o servidor MCP dele falam com a API direto, com um token pessoal. Nenhuma senha passa pelo terminal.

- **Entrar**: `POST /terminal/login` (`device_name`; sem login, limite `terminal-start`, 20 por hora por IP) devolve `device_code` (só o terminal tem; no banco, só o hash), `user_code` ("BCDF-GHJK", sem vogais), `verification_url` (`FRONT_URL/terminal?codigo=…`), `expires_in` (10 min) e `interval` (5 s). O terminal pergunta em `POST /terminal/login/poll` (`device_code` no corpo; limite `terminal-poll`): 202 esperando, 403 recusado, 410 vencido ou já usado, 200 com o `token` uma vez só.
- **Aprovar no navegador** (sessão do cookie, limite `terminal-approve`): `POST /terminal/logins/lookup` (`code`) mostra o aparelho; `POST /terminal/logins/approve` (`code`, `scope` `read` ou `write`, `projects` nulo para todos ou a lista de ids, todos da pessoa); `POST /terminal/logins/deny`. Código vencido ou desconhecido: 404. Aprovar avisa pelo sino (`terminal`).
- **Tokens**: `GET /terminal/tokens` (nome do aparelho, escopo, projetos, último uso), `DELETE /terminal/tokens/{id}` (revogar: a próxima chamada leva 401) e `DELETE /terminal/session` (o `rumo logout`, até com token só de leitura). "Sair de todos" e a senha nova apagam os tokens; 90 dias sem uso, o token deixa de valer.
- **O token** (`rumo_` + 40 caracteres, só o hash em `terminal_tokens`) vai em `Authorization: Bearer`. O `JwtAuthenticate` o recusa com 401 se o pedido vem do navegador (segredo do proxy, cookie `token` ou `Origin`) e com 403 em rota sem a marca `terminal` (`AllowsTerminal`) ou, se for só de leitura, em tudo que não é GET. As rotas marcadas: `/auth/me`, `/tasks` (lista, `search`, `holding`, `show`, `complete`, `play`, `pause`, `work`), `/subtasks/{id}/tick`, `/projects` (lista e `show`), mensagens e decisões do projeto e da tarefa (ler e escrever), `/projects/{id}/export` e `/terminal/session`.
- **Projetos**: o token sem todos os projetos vê só os da lista, e nenhuma tarefa sem projeto; quem aplica é `WorkAccess` (`Terminal::projectLimit`), em toda rota de uma vez.
- **Achar a tarefa**: `GET /tasks/search?q=` (até 10 abertas pelo título) e `GET /tasks/holding` (as tarefas em que a pessoa está com um bastão, a que está rodando primeiro). A tarefa sai com `project_title`, para o terminal mostrar o projeto sem outra chamada.
- **Pelo terminal**: mensagem e linha de trabalho escritas com o token levam `via: "terminal"`, e o app mostra "Ana, pelo terminal".

## Tarefas (Tasks)

O coração do sistema. As tarefas são sincronizadas em background pelo frontend.

### Regras de Negócio
- A avaliação ao concluir é opcional e só tem a dificuldade (ADR-019): `actual_difficulty` pode ir nulo, tanto no `PUT /tasks/{uuid}` quanto no `/complete`. A satisfação não existe mais: a coluna foi apagada (`limpeza_do_banco`). `rating_source` diz de onde veio a nota: `asked` (a pessoa marcou) ou nulo (sem nota). `default` só existe em registros antigos: a nota lembrada saiu (ADR-016).
- Cada etapa pode ter a dificuldade sentida (`subtasks.*.difficulty`, mesma escala da tarefa, opcional), enviada na lista de etapas do `PUT /tasks/{uuid}` (ADR-019). Sem a chave, a nota já gravada fica. A próxima ocorrência de uma tarefa periódica não herda a nota das etapas.
- Ao deletar uma tarefa, todas as subtasks e tags vinculadas são removidas.
- `PUT /tasks/{uuid}` com `subtasks`: a lista é a inteira. A que saiu é apagada; `id` que existe na tarefa é atualizado; `id` que não existe nela (o front gera no navegador) ou sem `id` é **criado**. O `id` enviado é mantido se estiver livre, para um reenvio não duplicar.
- Em andamento com cronômetro sempre tem `active_started_at`: passar para `in-progress` abre a sessão de quem pediu (ADR-027), e o início é o da sessão aberta mais antiga.
- **Limpeza em Massa (`DELETE /api/v1/tasks`):** Remove de forma irreversível e em cascata todas as tarefas e sub-tarefas associadas à conta do usuário autenticado no banco de dados.

### Exemplos de Chamada
```bash
# Completar uma tarefa
POST /api/v1/tasks/{uuid}/complete
Payload: { "actual_difficulty": "medium", "rating_source": "asked" }

# Limpar todas as tarefas do usuário autenticado
DELETE /api/v1/tasks
```

---

## Áreas de foco (ADR-009, ADR-016)

- Catálogo em `config/focus_areas.php` (categorias, categorias do sistema, contadores e padrões de cada área); regras em `App\FocusAreas\FocusAreaCatalog`. A área é só o pacote inicial: não esconde telas nem acrescenta campos (ADR-016). "Criar hábitos" e "Largar um hábito" viraram `habits` (migração `junta_areas_de_habito`).
- `GET /focus-areas`: `{ areas, active, onboarded, catalog }`. `areas` vazia vale Geral.
- `PUT /focus-areas` (`{ "areas": ["health", "work"], "skip_categories": ["Sono"] }`): grava a lista inteira, na ordem. Área nova cria as categorias e os contadores que faltam (comparando sem acento nem maiúsculas); área removida desliga o contador que nenhuma outra área usa. A primeira escolha marca `onboarded_at`. Devolve também `created_categories`.
- `Category::visibleTo`: "Outros" sempre; as demais categorias do sistema só com a área delas, com Geral ou quando a pessoa tem tarefa nelas.
- Não há campos por área: entregável, destinatário, matéria e os das etapas (séries, repetições e carga) foram apagados do banco (`limpeza_do_banco`).

---

## Hábitos (ADR-011, ADR-016)

- O hábito nasce ativo e pode ser pausado: `paused` (booleano) no `POST`/`PUT` vira `paused_at`, e retomar limpa. Não há estágios, vagas, questionário nem graduação, e o hábito não vira tarefa: o check-in é o registro. As colunas do funil e a tabela `automaticity_assessments` foram apagadas (`limpeza_do_banco`).
- Campos: `tracks_time`, `quantity_unit`, `weekly_target`, as versões `min_version`, `std_version` e `full_version`, `if_then_plan` e `environment_cue`.
- `POST /habits/{id}/checkins`: aceita `min`, `std`, `full` e `skip` (com `quantity` ou tempo, conforme o tipo). Um registro por dia (`updateOrCreate` pela data). Sem nota (ADR-019).
- `HabitCheckin::DONE_VERSIONS` (`min`, `std`, `full`): o que conta como dia feito.

---

## Energia do dia (ADR-016)

- `GET /energy?from=AAAA-MM-DD&to=AAAA-MM-DD`: os dias respondidos, `{ date, level }`.
- `PUT /energy` (`{ "level": "low" | "normal" | "good", "date"? }`): uma resposta por dia no fuso da pessoa; responder de novo troca. Substitui os check-ins de físico e mental e a Estamina.

---

## Etapa não feita

- `subtasks.skipped`: a pessoa disse, ao concluir, que não fez a etapa (ex.: um exercício do treino).
- `PUT /tasks/{uuid}` com `status: completed` aceita `subtasks.*.skipped`; `POST /tasks/{uuid}/complete` aceita `skipped_subtasks` (lista de ids, só da própria tarefa).
- Ao concluir, as etapas que faltavam viram feitas, menos as não feitas. Feita sem data ganha a data da conclusão. A próxima ocorrência periódica começa sem etapa feita nem não feita.
- Compartilhar é só no front: o texto não passa pela API.

---

## Registro com ou sem tempo (ADR-010, ADR-016)

- `tracks_time` (padrão `true`) nas tarefas; `tracks_time` e `quantity_unit` nos hábitos; `quantity` no check-in.
- A tarefa não aceita mais quantidade: contar é do contador (ADR-013) ou do check-in do hábito. As colunas de quantidade da tarefa foram apagadas (`limpeza_do_banco`). `POST /tasks/{uuid}/increment`, `GET /stats/quantities` e `/settings/tracking` saíram.

---

## Avaliação ao concluir

Só a dificuldade real, opcional (ADR-016, ADR-019): as esperadas, a preferência "a cada 3", a nota lembrada e a satisfação saíram.

- `GET /settings/rating`: `{ rate_difficulty }`. `PUT /settings/rating` com `rate_difficulty` (obrigatório); vem ligada por padrão (ADR-019). Desligar não apaga nota nenhuma. A satisfação e a nota lembrada não existem mais no banco.
- `GET /stats/review?period=week|month` (com `week=AAAA-Www` ou `month=AAAA-MM`): os números do período e do anterior, as tarefas concluídas com estimativa, tempo e notas reais, o total de cada contador e os dias de pouca energia. A Revisão calcula as seções no front.

---

## Link público de compartilhamento (ADR-012)

Um link só de leitura para uma tarefa, um treino ou um hábito. Um link ativo por item; criar de novo troca o endereço.

- `GET /share-links?kind=task|habit&target_id=<uuid>`: `{ link }` ativo do item, ou `{ link: null }`. `habit` é o resumo do dia de um hábito.
- `POST /share-links` (`kind`, `target_id`, `includes` com `time`, `rating`, `comments`, `expires_in_days` 1, 7, 30 ou nulo): cria o link e apaga o anterior do mesmo item. Guarda o fuso do `X-Timezone`, que decide o "hoje" da página pública.
- `DELETE /share-links/{uuid}`: desativa (apaga a linha).
- `GET /public/shares/{token}` (**sem login**, 30 por minuto por IP): `{ kind, today, expires_at, task }` ou `{ kind, today, expires_at, habit, checkins }`. Só os campos do texto da fase 4; tempo, avaliação (a dificuldade da tarefa e a de cada etapa) e comentário (`tasks.comments`, gravado ao concluir) só se marcados. Nunca ids, categoria, e-mails, gatilhos ou notas. Link vencido, desativado, de item apagado ou inexistente: 404 igual para todos.

---

## Categorias

Permite organizar as tarefas por etiquetas coloridas.

### Regras de Negócio
- Categorias com `is_system = true` não podem ser deletadas.
- Usuários podem criar categorias personalizadas que serão mescladas na listagem geral.
- Categoria arquivada (`archived_at`, ADR-024) continua na listagem com `archived: true`: o front a tira dos seletores, mas o histórico segue mostrando o nome. Água e Leitura foram arquivadas por uma migração, porque viraram contadores (ADR-013).

---

## Sequência (ADR-024)

- `GET/PUT /settings/streak` (`{ "streak_days": "weekdays" | "mon_sat" | "all" }`): dias que contam na sequência do Início. Sem escolha, vale o padrão das áreas de foco: `weekdays` para quem escolheu só Trabalho, `all` para os demais (`App\Streak\StreakDays`).
- `GET /stats/streak`: `streak_days`, `days` (dias no fuso da pessoa com ao menos uma conclusão de tarefa ou hábito feito, até 400 dias atrás) e `recurring` (para cada tarefa periódica ativa, as ocorrências da série com `due` e `completed_at`, da mais recente para a mais antiga). A regra da sequência fica no front (`lib/streak.ts`).
- Tarefa semanal pode ter `periodic_weekdays` (lista de 0 = domingo a 6 = sábado, ex.: `[0, 1]` para domingo e segunda). A próxima ocorrência vai ao próximo dia escolhido no fuso do `X-Timezone`; vazio repete no mesmo dia da semana. Fora da semanal, o campo é ignorado (fica `null`).
- As ocorrências de uma tarefa periódica levam o mesmo `series_id` (o id da primeira), gravado pelo `TaskRecurrenceService` ao gerar a próxima. A migração reconstruiu a série das ocorrências antigas por pessoa, título e intervalo.

---

## E-mail (ADR-020)

Não há rota de e-mail: quem envia é o código da API, pela porta `App\Email\EmailGateway`.

- Monte um `OutgoingEmail` (destinatário, assunto, modelo em `resources/views/emails`, dados e tipo) e chame `send()`. Nunca use `Mail::` fora de `App\Email`.
- O adaptador de hoje (`LaravelMailGateway`) usa o mailer de `MAIL_MAILER`: Mailpit no Docker local (http://localhost:8025), `log` no Render.
- Nos testes, troque a porta por `RecordingEmailGateway` e confira `sent('tipo')`.
- `php artisan rumo:email-teste {para}` manda um e-mail de teste.

## Security Middleware

- `ValidateTokenExpiration`: Intercepta cada request para garantir que o token não tenha mais de 24 horas de inatividade. Caso positivo, retorna `401 Unauthorized`.
