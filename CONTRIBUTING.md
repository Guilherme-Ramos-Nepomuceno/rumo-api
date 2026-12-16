# Como contribuir

As regras de commit, branch e PR são as mesmas do front e estão no [CONTRIBUTING.md do Rumo](https://github.com/Guilherme-Ramos-Nepomuceno/Rumo/blob/main/CONTRIBUTING.md) (ADR-021, em `Rumo/docs/adr`). Aqui fica o que é próprio da API.

Uma vez por clone, ligue o hook que confere a mensagem ao gravar:

```sh
git config core.hooksPath .githooks
git config rebase.autoSquash true
```

## Em resumo

- Assunto `tipo(escopo): efeito para quem usa`, com no máximo 72 caracteres e sem ponto final. Escopo da área: `tarefas`, `habitos`, `contadores`, `auth`, `email`, `deps`, `ci`...
- Corpo obrigatório em `fix` e `perf` (a causa) e acima de 100 linhas alteradas (sem contar o `composer.lock`).
- Um assunto por commit e por branch. Mudança que também mexe no front usa a branch de mesmo nome nos dois repositórios.
- Ajuste antes da revisão: `git commit --fixup=<sha>` e `git rebase -i --autosquash origin/main`.
- Tudo entra na `main` por PR com o CI verde, por merge commit.

## Teste

- Código novo ou alterado em `app/` vem com o teste em `tests/` no mesmo commit. Se o teste ficou no front, o corpo diz onde: `Teste: rumo, lib/<arquivo>.test.ts`.
- A suíte roda em SQLite em memória, dentro do container: `docker exec rumo-api-app-1 php artisan test`.
- Migration nova ou rota mudada: rode também `docker exec rumo-api-app-1 php artisan migrate --force` e `optimize:clear`, para o banco local refletir a mudança.

## Débito técnico

O CI barra o PR com formatação fora do Pint, erro do Larastan (nível 5) ou marcador TODO/FIXME no código ([ADR-023](https://github.com/Guilherme-Ramos-Nepomuceno/Rumo/blob/main/docs/adr/023-debito-tecnico-no-ci.md)). Antes do commit: `docker exec rumo-api-app-1 composer check:debt`. Para formatar: `docker exec -u root rumo-api-app-1 ./vendor/bin/pint` (como root porque a pasta montada é do root).

## Checar à mão

```sh
node scripts/check-commits.mjs            # commits de origin/main..HEAD
docker exec rumo-api-app-1 composer check:debt   # Pint, Larastan e marcadores
```
