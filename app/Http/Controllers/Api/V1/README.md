# API V1 - Documentação Técnica

Este módulo contém os controladores responsáveis pela interface de comunicação REST do sistema Rumo.

## Autenticação

JWT em cookie HttpOnly (validade de 7 dias), revogado no logout. Login e cadastro têm rate limit por IP.

### Endpoints
- `POST /auth/register`: Criação de novo usuário.
- `POST /auth/login`: Autenticação e retorno de Bearer Token.
- `GET /auth/me`: Retorna os dados do usuário autenticado.

---

## Tarefas (Tasks)

O coração do sistema. As tarefas são sincronizadas em background pelo frontend.

### Regras de Negócio
- Uma tarefa só pode ser movida para `completed` através do endpoint `/complete`, que exige dados de satisfação e dificuldade.
- Ao deletar uma tarefa, todas as subtasks e tags vinculadas são removidas.
- **Limpeza em Massa (`DELETE /api/v1/tasks`):** Remove de forma irreversível e em cascata todas as tarefas e sub-tarefas associadas à conta do usuário autenticado no banco de dados.

### Exemplos de Chamada
```bash
# Completar uma tarefa
POST /api/v1/tasks/{uuid}/complete
Payload: { "actual_difficulty": "medium", "actual_satisfaction": 5 }

# Limpar todas as tarefas do usuário autenticado
DELETE /api/v1/tasks
```

---

## Categorias

Permite organizar as tarefas por etiquetas coloridas.

### Regras de Negócio
- Categorias com `is_system = true` não podem ser deletadas.
- Usuários podem criar categorias personalizadas que serão mescladas na listagem geral.

---

## Security Middleware

- `ValidateTokenExpiration`: Intercepta cada request para garantir que o token não tenha mais de 24 horas de inatividade. Caso positivo, retorna `401 Unauthorized`.
