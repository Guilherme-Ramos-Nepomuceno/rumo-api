# Rumo Backend API 🚀

[![Laravel Version](https://img.shields.io/badge/Laravel-11.x-red.svg)](https://laravel.com)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![Status](https://img.shields.io/badge/status-development-orange.svg)]()

Backend robusto para a plataforma **Rumo**, focado em sincronização offline-first, gestão de tarefas via Kanban e análises preditivas de produtividade.

## 🛠️ Quick Start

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

## 🏗️ Architecture Graph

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

## 🔑 Environment Variables

| Key | Description | Required | Default |
|-----|-------------|----------|---------|
| `DB_CONNECTION` | Driver do banco de dados | Y | `pgsql` |
| `DB_HOST` | Host do banco | Y | `127.0.0.1` |
| `DB_DATABASE` | Nome do banco | Y | `rumo_db` |
| `SANCTUM_STATEFUL_DOMAINS` | Domínios para SPA Auth | N | - |
| `TOKEN_EXPIRATION_HOURS` | Limite de inatividade | Y | `24` |

---

## 📚 Index de Funcionalidades

- [Módulo de Autenticação](app/Http/Controllers/Api/V1/README.md#autenticação)
- [Gestão de Tarefas (Tasks)](app/Http/Controllers/Api/V1/README.md#tarefas)
- [Categorias e Labels](app/Http/Controllers/Api/V1/README.md#categorias)
- [Sincronização e Reordenação](app/Services/README.md)

---
> Elaborado pelo Antigravity Documentation Architect.
