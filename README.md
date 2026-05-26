# Rumo Backend API

[![Laravel Version](https://img.shields.io/badge/Laravel-11.x-red.svg)](https://laravel.com)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![Status](https://img.shields.io/badge/status-development-orange.svg)]()

Backend robusto para a plataforma **Rumo**, focado em sincronização offline-first, gestão de tarefas via Kanban e análises preditivas de produtividade.

## Quick Start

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

## Architecture Graph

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

## Environment Variables

| Key | Description | Required | Default |
|-----|-------------|----------|---------|
| `DB_CONNECTION` | Driver do banco de dados | Y | `pgsql` |
| `DB_HOST` | Host do banco | Y | `127.0.0.1` |
| `DB_DATABASE` | Nome do banco | Y | `rumo_db` |
| `SANCTUM_STATEFUL_DOMAINS` | Domínios para SPA Auth | N | - |
| `TOKEN_EXPIRATION_HOURS` | Limite de inatividade | Y | `24` |

---

## Features

- [Módulo de Autenticação](app/Http/Controllers/Api/V1/README.md#autenticação)
- [Gestão de Tarefas (Tasks)](app/Http/Controllers/Api/V1/README.md#tarefas)
- [Categorias e Labels](app/Http/Controllers/Api/V1/README.md#categorias)
- [Sincronização e Reordenação](app/Services/README.md)

---

## Security Implementation

Comprehensive security hardening implemented based on pentest findings. All critical and high-priority vulnerabilities have been addressed.

### Critical Fixes

**CategoryPolicy - Authorization Control**
- Created `CategoryPolicy` with view, update, delete authorization checks
- Validates that user_id matches the category owner
- Prevents deletion of system categories
- Registered policy in `AuthServiceProvider`
- Impact: Prevents unauthorized category manipulation across user accounts

**Date Parameter Validation - StatsController**
- Added validation to `activity()` method: `start_date` and `end_date` validated with `date_format:Y-m-d`
- Added validation to `performance()` method: `month` validated with `date_format:Y-m`
- Impact: Prevents malformed date inputs and potential edge-case vulnerabilities

### High Priority Fixes

**Rate Limiting - /sync Endpoint**
- Added `throttle:30,1` middleware to `/sync` endpoint
- Impact: Limits sync operations to 30 requests per minute per user

**httpOnly Cookies - Auth Tokens**
- Backend returns token in httpOnly cookie (secure, httpOnly, SameSite=lax flags)
- Still returns token in response body for backward compatibility
- Middleware checks both Authorization header and cookie for token
- Frontend sends `credentials: 'include'` with all API requests
- Impact: Token is protected from XSS access while maintaining backward compatibility

**CSS Injection Prevention - Chart Component**
- Added `isValidCSSColor` validator function to prevent CSS/HTML injection
- Validates colors before including in dangerouslySetInnerHTML
- Pattern: `/^(#[0-9a-f]{3}([0-9a-f]{3})?|rgb(a)?\([^)]*\)|hsl(a)?\([^)]*\)|[a-z]+)$/i`
- Impact: Prevents malicious CSS or HTML injection through chart colors

### Medium Priority Fixes

**Debug Mode Configuration**
- `.env.example` includes security note about APP_DEBUG and APP_ENV
- For production: `APP_DEBUG=false`, `APP_ENV=production`, `LOG_LEVEL=warning` or higher

**Password Complexity Validation**
- Passwords require 12 characters minimum (increased from 8)
- Must include: uppercase, lowercase, digit, and special character (!@#$%^&*)
- Impact: Enforces strong passwords resistant to brute-force attacks

### Already Secure (Verified)

✓ **TaskPolicy** - Proper authorization checks in place
✓ **Mass Assignment Protection** - Fillable arrays properly defined
✓ **SQL Injection** - Prepared statements via Eloquent ORM
✓ **Token Expiration** - ValidateTokenExpiration middleware enforces 24-hour limit
✓ **User Isolation** - All queries filtered by authenticated user's user_id
✓ **CSRF** - Built-in Laravel CSRF protection for form submissions

### Deployment Notes

For production deployment:

1. **Environment Variables:**
   - `APP_DEBUG=false`
   - `APP_ENV=production`
   - `LOG_LEVEL=warning`

2. **CORS Configuration:**
   - If backend and frontend are on different domains, ensure:
   - `allowed_origins` includes frontend domain
   - `supports_credentials` is enabled
   - `allowed_methods` includes DELETE, PUT, PATCH

3. **Database Credentials:**
   - Store in secure environment variables, NOT in .env
   - Use separate read-only replicas for reports if possible

4. **Token Security:**
   - Monitor `/sync` rate limiting in logs
   - Consider implementing IP-based rate limiting for additional protection
   - Monitor token creation for unusual patterns

### Future Enhancements

- **Content Security Policy (CSP):** Add CSP headers to prevent XSS
- **CORS Hardening:** Implement stricter CORS policy
- **API Versioning:** Consider API versioning for future breaking changes
- **Audit Logging:** Log sensitive operations (category deletion, auth events)
- **Two-Factor Authentication:** Implement 2FA for additional security
