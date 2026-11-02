# Rumo Backend API

[![Versão do Laravel](https://img.shields.io/badge/Laravel-13.x-red.svg)](https://laravel.com)
[![Licença](https://img.shields.io/badge/licença-MIT-blue.svg)](LICENSE)
[![Status](https://img.shields.io/badge/status-desenvolvimento-orange.svg)]()

Backend robusto para a plataforma **Rumo**, focado em gestão de tarefas via Kanban e análises preditivas de produtividade.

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
| `JWT_SECRET` | Segredo de assinatura dos tokens JWT (validade de 7 dias, em `config/jwt.php`) | S | - |
| `FRONT_PROXY_SECRET` | Segredo compartilhado com o front (`API_PROXY_SECRET` lá). Só com ele o header `X-Rumo-Client-Ip` é aceito como IP do usuário no rate limit | S em produção | - |
| `TRUSTED_PROXIES` | Proxies confiáveis para o `X-Forwarded-For`. No Render use `*`; deixe vazio sem um proxy na frente | N | - |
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

### Notas de Deploy

Para o deploy em produção:

1. **Variáveis de Ambiente:**
   - `APP_DEBUG=false`
   - `APP_ENV=production`
   - `LOG_LEVEL=warning`

2. **Configuração de CORS:**
   - Defina `CORS_ALLOWED_ORIGINS` com o domínio do frontend (ex.: `https://app.exemplo.com`)
   - Sem a variável, só `http://localhost:3000` é liberado

3. **Credenciais do Banco:**
   - Armazene em variáveis de ambiente seguras, NÃO no .env
   - Use réplicas somente leitura separadas para relatórios, se possível

4. **Segurança dos Tokens:**
   - Monitore respostas 429 do login nos logs
   - Monitore a criação de tokens em busca de padrões incomuns

### Melhorias Futuras

- **Versionamento de API:** Considerar o versionamento da API para futuras mudanças incompatíveis
- **Log de Auditoria:** Registrar operações sensíveis (exclusão de categorias, eventos de autenticação)
- **Autenticação de Dois Fatores:** Implementar 2FA para segurança adicional
