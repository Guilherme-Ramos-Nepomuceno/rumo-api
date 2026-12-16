# Instruções para agentes

As regras do projeto (front e API) estão no `CLAUDE.md` do front (`Rumo/CLAUDE.md`), e as decisões, nos ADRs de `Rumo/docs/adr`. Leia os da área antes de mexer.

## Commits e branches (ADR-021)

Siga o `CONTRIBUTING.md`. Em resumo:

- Assunto `tipo(escopo): efeito para quem usa`, com no máximo 72 caracteres. Corpo obrigatório em `fix`/`perf` e acima de 100 linhas.
- Um assunto por commit e por branch. Um assunto novo que aparece no meio vai para outra branch, a partir da `main`: avise em vez de commitar na branch atual.
- Ajuste em commit ainda não revisado: `git commit --fixup=<sha>`, não um commit novo.
- Antes de dizer que terminou, rode `node scripts/check-commits.mjs` e corrija o que ele acusar.

## E-mail (ADR-020)

Nada fora de `App\Email` chama `Mail::` nem cria Mailable: o envio passa por `EmailGateway`. No teste, troque a porta por `RecordingEmailGateway`.

## Dado pessoal

Este repositório é público. Teste, factory, seeder e comentário usam só dado inventado ("Ana", `ana@exemplo.com`). Nunca cole trecho de log, banco ou print real, nem com o nome trocado.

## Testes

A suíte roda no container, em SQLite em memória: `docker exec rumo-api-app-1 php artisan test`. Ela não toca no PostgreSQL local; migration nova pede `php artisan migrate --force` e `optimize:clear` no container.

Antes do commit, rode também `docker exec rumo-api-app-1 composer check:debt` (Pint, Larastan nível 5 e marcadores TODO/FIXME, ADR-023). O Pint formata com `docker exec -u root rumo-api-app-1 ./vendor/bin/pint`.
