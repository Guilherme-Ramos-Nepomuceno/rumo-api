# Rumo Backend API

[![Versão do Laravel](https://img.shields.io/badge/Laravel-13.x-red.svg)](https://laravel.com)
[![Licença](https://img.shields.io/badge/licença-MIT-blue.svg)](LICENSE)
[![Status](https://img.shields.io/badge/status-desenvolvimento-orange.svg)]()

Backend robusto para a plataforma **Rumo**, focado em sincronização offline-first, gestão de tarefas via Kanban e análises preditivas de produtividade.

## Início Rápido

Para rodar o projeto em menos de 2 minutos utilizando Docker (Laravel Sail):

```bash
# 1. Instale as dependências (caso não tenha rodado ainda)
docker run --rm -u "$(id -u):$(id -g)" -v "$(pwd):/var/www/html" -w /var/www/html composer install

# 2. Configure o ambiente
cp .env.example .env
./vendor/bin/sail artisan key:generate

# 3. Suba os containers
./vendor/bin/sail up -d

# 4. Rode as migrations e seeders
./vendor/bin/sail artisan migrate --seed
```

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
| `SANCTUM_STATEFUL_DOMAINS` | Domínios para SPA Auth | N | - |
| `TOKEN_EXPIRATION_HOURS` | Limite de inatividade | S | `24` |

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
- PHP **8.4 ou superior** (as dependências travadas no `composer.lock`, como o Symfony 8, exigem PHP >= 8.4), com as extensões `pdo_sqlite`, `sqlite3`, `mbstring` e `openssl`.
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
- `tests/Concerns/RefreshDatabaseInDependencyOrder.php`: recria o schema a cada teste. As migrations rodam em duas etapas porque `2024_01_01_000001_make_task_dates_nullable` altera a tabela `tasks` antes de ela ser criada; ver `tests/Feature/MigrationsTest.php`.

Testes marcados como **incompletos** (`markTestIncomplete`) documentam bugs conhecidos que ainda não foram corrigidos; a mensagem de cada um descreve o problema.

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

**Rate Limiting - Endpoint /sync**
- Adicionado o middleware `throttle:30,1` ao endpoint `/sync`
- Impacto: limita as operações de sincronização a 30 requisições por minuto por usuário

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
✓ **Expiração de Token** - Middleware ValidateTokenExpiration aplica o limite de 24 horas
✓ **Isolamento de Usuários** - Todas as consultas filtradas pelo user_id do usuário autenticado
✓ **CSRF** - Proteção CSRF nativa do Laravel para envio de formulários

### Notas de Deploy

Para o deploy em produção:

1. **Variáveis de Ambiente:**
   - `APP_DEBUG=false`
   - `APP_ENV=production`
   - `LOG_LEVEL=warning`

2. **Configuração de CORS:**
   - Se backend e frontend estiverem em domínios diferentes, garanta que:
   - `allowed_origins` inclua o domínio do frontend
   - `supports_credentials` esteja habilitado
   - `allowed_methods` inclua DELETE, PUT, PATCH

3. **Credenciais do Banco:**
   - Armazene em variáveis de ambiente seguras, NÃO no .env
   - Use réplicas somente leitura separadas para relatórios, se possível

4. **Segurança dos Tokens:**
   - Monitore o rate limiting do `/sync` nos logs
   - Considere implementar rate limiting por IP para proteção adicional
   - Monitore a criação de tokens em busca de padrões incomuns

### Melhorias Futuras

- **Content Security Policy (CSP):** Adicionar headers CSP para prevenir XSS
- **Endurecimento de CORS:** Implementar uma política de CORS mais restrita
- **Versionamento de API:** Considerar o versionamento da API para futuras mudanças incompatíveis
- **Log de Auditoria:** Registrar operações sensíveis (exclusão de categorias, eventos de autenticação)
- **Autenticação de Dois Fatores:** Implementar 2FA para segurança adicional
