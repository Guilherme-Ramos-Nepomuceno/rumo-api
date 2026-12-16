# Rumo Backend API

[![Versão do Laravel](https://img.shields.io/badge/Laravel-13.x-red.svg)](https://laravel.com)
[![Licença](https://img.shields.io/badge/licença-MIT-blue.svg)](LICENSE)
[![Status](https://img.shields.io/badge/status-desenvolvimento-orange.svg)]()

Backend robusto para a plataforma **Rumo**, focado em gestão de tarefas via Kanban e análises preditivas de produtividade.

## Início Rápido

Para rodar o projeto em menos de 2 minutos utilizando Docker:

```bash
# 1. Configure o ambiente (preencha DB_* e JWT_SECRET)
cp .env.example .env

# 2. Suba a API (porta 8080) e o PostgreSQL
docker compose up -d --build
```

O container da API roda PHP-FPM e nginx juntos — a mesma imagem usada no Render. Ao subir, ele roda as migrations e cria as categorias do sistema. O `docker-compose.override.yml` (local, fora do Git) pode trocar o build para o stage `development`, com xdebug e o código montado por volume.

### E-mail no local (Mailpit)

O `docker compose` sobe também o Mailpit, uma caixa de e-mail falsa: tudo o que a API envia aparece em **http://localhost:8025** e nada chega a uma caixa de verdade. Para conferir o envio:

```bash
docker exec rumo-api-app-1 php artisan rumo:email-teste voce@exemplo.com
```

O código envia sempre pela porta `App\Email\EmailGateway` (ADR-020 no repositório do front). Trocar o Mailpit por um provedor de verdade é trocar a configuração, sem mexer em quem envia.

### Pessoas de demonstração

```bash
docker exec rumo-api-app-1 php artisan db:seed --class=DemoSeeder
```

Cria uma pessoa com a área Geral e uma por área de foco, todas com a senha `Rumo@Demo2026`. Os dados ficam relativos ao dia de hoje: rodar de novo apaga e recria só essas pessoas. Não roda sozinho no start do container e, em produção, pede confirmação.

| E-mail | Área | O que tem |
|--------|------|-----------|
| `geral@rumo.test` | Geral | Tudo: Kanban, projetos, três contadores, hábitos, energia e seis semanas de histórico |
| `saude@rumo.test` | Saúde | Treinos com etapas, água no Início, alongamento como hábito, energia |
| `trabalho@rumo.test` | Trabalho | Kanban cheio (em andamento, pausada, atrasadas), três projetos, seis semanas avaliadas |
| `estudo@rumo.test` | Estudo | Categorias por matéria, leitura em páginas no contador, flashcards como hábito |
| `habitos@rumo.test` | Hábitos | Hábitos de construir ativos e pausados, energia |

O código fica em `database/seeders/DemoSeeder.php` e `database/seeders/Demo/` (um arquivo por área). Ao mudar uma tela, ajuste o perfil da área para ela continuar com dados.

---

## Diagrama de Arquitetura

O projeto segue os princípios de **Clean Architecture** adaptados para o ecossistema Laravel, garantindo que a lógica de negócio esteja isolada da camada de transporte (HTTP).

```mermaid
graph TD
    A[Request] --> B[Controller]
    B --> C[Service Layer]
    C --> D[Models / Eloquent]
    D --> E[(PostgreSQL)]
    
    subgraph "Camada de Aplicação"
    B
    end
    
    subgraph "Coração do Sistema"
    C
    end
    
    subgraph "Camada de Dados"
    D
    end
```

### Estrutura de Pastas
- `app/Http/Controllers/Api/V1/`: Handlers das requisições (apenas Request/Response).
- `app/Services/`: Lógica de negócio (Cálculo de progresso, Reordenação, Recorrência).
- `app/Models/`: Entidades e relacionamentos do banco de dados.
- `app/Http/Middleware/`: Regras de segurança (ex: Token Expiration).

---

## Variáveis de Ambiente

| Chave | Descrição | Obrigatória | Padrão |
|-------|-----------|-------------|--------|
| `DB_CONNECTION` | Driver do banco de dados | S | `pgsql` |
| `DB_HOST` | Host do banco | S | `127.0.0.1` |
| `DB_DATABASE` | Nome do banco | S | `rumo_db` |
| `JWT_SECRET` | Segredo de assinatura dos tokens JWT (validade de 7 dias, em `config/jwt.php`) | S | - |
| `FRONT_PROXY_SECRET` | Segredo compartilhado com o front (`API_PROXY_SECRET` lá). Só com ele o header `X-Rumo-Client-Ip` é aceito como IP do usuário no rate limit | S em produção | - |
| `TRUSTED_PROXIES` | Proxies confiáveis para o `X-Forwarded-For`. No Render use `*`; deixe vazio sem um proxy na frente | N | - |
| `APP_USER_TIMEZONE` | Fuso padrão para agrupar datas por dia quando o front não manda `X-Timezone` (o front manda o fuso do navegador). As datas ficam em UTC no banco | N | `America/Sao_Paulo` |
| `MAIL_MAILER` | Por onde o e-mail sai (ADR-020). No `docker compose` local é sempre `smtp` para o Mailpit. No Render, enquanto não há provedor, `log`: o e-mail vai para o log e não chega a ninguém. Com domínio próprio, `resend` mais `RESEND_API_KEY` | N | `log` |
| `MAIL_FROM_ADDRESS` | Remetente dos e-mails | N | `hello@example.com` |
| `CORS_ALLOWED_ORIGINS` | Origens liberadas no CORS, separadas por vírgula. O front oficial usa o mesmo domínio (via proxy) e não precisa disso | N | `http://localhost:3000` |

---

## Funcionalidades

- [Módulo de Autenticação](app/Http/Controllers/Api/V1/README.md#autenticação)
- [Gestão de Tarefas (Tasks)](app/Http/Controllers/Api/V1/README.md#tarefas)
- [Categorias e Labels](app/Http/Controllers/Api/V1/README.md#categorias)
- [Sincronização e Reordenação](app/Services/README.md)

---

## Testes

A suíte usa PHPUnit e roda em **SQLite em memória** (configurado no `phpunit.xml`), então não precisa de PostgreSQL nem de `.env` específico para testes.

Pré-requisitos:
- PHP **8.4.1 ou superior** (exigido pelo `composer.json`; o Symfony 8.1 travado no `composer.lock` pede PHP >= 8.4.1), com as extensões `pdo_sqlite`, `sqlite3`, `mbstring` e `openssl`.
- Dependências instaladas: `composer install`.

Para rodar a suíte completa:

```bash
php artisan test
# ou
vendor/bin/phpunit
```

Organização:
- `tests/Unit/Services/`: testes dos serviços (`TaskProgressService`, `KanbanSortService`, `TaskRecurrenceService`, `JwtService`).
- `tests/Unit/Policies/`: testes das policies (`TaskPolicy`, `CategoryPolicy`).
- `tests/Feature/Authorization/`: testes HTTP (rotas `/api/v1` com JWT real) garantindo que um usuário não vê, lista, edita nem exclui dados de outro.
- `tests/Feature/MigrationsTest.php`: garante que as migrations rodam do zero e fazem rollback completo.

Os testes que usam banco usam o trait `RefreshDatabase` do Laravel, que recria o schema (sqlite em memória) a cada teste.

---

## Implementação de Segurança

Endurecimento de segurança abrangente, implementado a partir dos achados de um pentest. Todas as vulnerabilidades críticas e de alta prioridade foram tratadas.

### Correções Críticas

**CategoryPolicy - Controle de Autorização**
- Criada a `CategoryPolicy` com verificações de autorização para view, update e delete
- Valida se o user_id corresponde ao dono da categoria
- Impede a exclusão de categorias do sistema
- Policy registrada no `AuthServiceProvider`
- Impacto: impede a manipulação não autorizada de categorias entre contas de usuários

**Validação de Parâmetros de Data - StatsController**
- Adicionada validação ao método `activity()`: `start_date` e `end_date` validados com `date_format:Y-m-d`
- Adicionada validação ao método `performance()`: `month` validado com `date_format:Y-m`
- Impacto: impede entradas de data malformadas e possíveis vulnerabilidades em casos de borda

### Correções de Alta Prioridade

**Rate Limiting - Login e Cadastro**
- `POST /auth/login`: 5 tentativas por minuto por IP (limitador `login`)
- `POST /auth/register`: 10 cadastros por hora por IP (limitador `register`)
- Código de e-mail (ADR-026): 6 envios por hora (`email-code`) e 10 tentativas por minuto (`email-confirm`), por pessoa, além das 5 tentativas por código
- Convites (ADR-026): 30 por hora por pessoa (`invites`), 30 consultas de link por minuto por IP (`invite-lookup`) e 10 aceites por minuto por pessoa (`invite-accept`)
- Os limitadores são nomeados (`AppServiceProvider`) para que um não gaste a cota do outro
- Impacto: impede força bruta de senha e criação de contas em massa

**Token só em Cookie HttpOnly**
- Login e cadastro devolvem o JWT apenas no cookie `token` (`HttpOnly`, `SameSite=Lax`, `Secure` em produção) — nunca no corpo
- O front acessa a API pelo próprio domínio (proxy do Next), então o cookie é first-party
- Toda resposta 401 apaga o cookie, para um token inválido não ficar preso no navegador
- Atrás do proxy, o rate limit usa o IP real enviado em `X-Rumo-Client-Ip`, aceito só com `X-Rumo-Proxy-Secret` correto

**Revogação de Token no Logout**
- Cada JWT tem um `jti`; o logout guarda esse `jti` no cache até o token expirar
- O middleware recusa tokens revogados e tokens sem `jti` (emitidos antes desta mudança)
- Impacto: um token vazado deixa de valer quando o usuário sai, sem derrubar as outras sessões

**Cookies httpOnly - Tokens de Autenticação**
- O backend retorna o token em um cookie httpOnly (flags secure, httpOnly, SameSite=lax)
- O token continua sendo retornado no corpo da resposta, por compatibilidade
- O middleware verifica tanto o header Authorization quanto o cookie
- O frontend envia `credentials: 'include'` em todas as requisições à API
- Impacto: o token fica protegido contra acesso via XSS, mantendo a compatibilidade

**Prevenção de Injeção de CSS - Componente de Gráfico**
- Adicionada a função validadora `isValidCSSColor` para impedir injeção de CSS/HTML
- Valida as cores antes de incluí-las em dangerouslySetInnerHTML
- Padrão: `/^(#[0-9a-f]{3}([0-9a-f]{3})?|rgb(a)?\([^)]*\)|hsl(a)?\([^)]*\)|[a-z]+)$/i`
- Impacto: impede injeção maliciosa de CSS ou HTML através das cores do gráfico

### Correções de Média Prioridade

**Configuração do Modo Debug**
- O `.env.example` inclui uma nota de segurança sobre APP_DEBUG e APP_ENV
- Para produção: `APP_DEBUG=false`, `APP_ENV=production`, `LOG_LEVEL=warning` ou superior

**Validação de Complexidade de Senha**
- Senhas exigem no mínimo 12 caracteres (antes eram 8)
- Devem incluir: letra maiúscula, letra minúscula, dígito e caractere especial (!@#$%^&*)
- Impacto: exige senhas fortes, resistentes a ataques de força bruta

### Já Seguro (Verificado)

✓ **TaskPolicy** - Verificações de autorização adequadas
✓ **Proteção contra Mass Assignment** - Arrays fillable definidos corretamente
✓ **SQL Injection** - Prepared statements via Eloquent ORM
✓ **Expiração de Token** - O JWT expira em 7 dias (`config/jwt.php`) e é revogado no logout
✓ **Isolamento de Usuários** - Todas as consultas filtradas pelo user_id do usuário autenticado
✓ **CSRF** - Proteção CSRF nativa do Laravel para envio de formulários

### Deploy (Render)

O `render.yaml` descreve a API (Docker) e o PostgreSQL. No Render: **New > Blueprint** e aponte para este repositório.

1. **Antes do primeiro deploy**, preencha no painel:
   - `APP_KEY` — gere com `php artisan key:generate --show`
   - `FRONT_PROXY_SECRET` — o mesmo valor de `API_PROXY_SECRET` no projeto da Vercel
2. O resto já vem no blueprint: `APP_ENV=production`, `APP_DEBUG=false`, `JWT_SECRET` gerado, `TRUSTED_PROXIES=*`, banco via `DB_URL`, logs em stderr.
3. **Deploy automático**: a cada push na `main`, depois que o CI do GitHub Actions passa (`autoDeployTrigger: checksPass`).
4. **Planos**: o blueprint usa os planos gratuitos para teste — o serviço hiberna sem uso e o banco gratuito expira. Troque antes de ter usuários reais.
5. **CORS**: o front oficial acessa a API pelo próprio domínio (proxy da Vercel), então não precisa de `CORS_ALLOWED_ORIGINS`.

**Segurança dos Tokens:**
   - Monitore respostas 429 do login nos logs
   - Monitore a criação de tokens em busca de padrões incomuns

### Melhorias Futuras

- **Versionamento de API:** Considerar o versionamento da API para futuras mudanças incompatíveis
- **Log de Auditoria:** Registrar operações sensíveis (exclusão de categorias, eventos de autenticação)
- **Autenticação de Dois Fatores:** Implementar 2FA para segurança adicional

## Segurança

Achou uma falha? Relate em particular, como descrito em [SECURITY.md](SECURITY.md), e não numa issue pública.

## Licença

[PolyForm Noncommercial 1.0.0](LICENSE): uso, estudo e modificação são livres para fins não comerciais, desde que mantido o aviso de autoria. O uso comercial depende de autorização do autor.
