<!-- Regras: CONTRIBUTING.md (ADR-021, no Rumo). Apague o que não se aplica. -->

## O que muda para quem usa

<!-- Uma ou duas frases. Se precisar de "e também", talvez sejam dois PRs. -->

## Como conferir

- [ ] `docker exec rumo-api-app-1 php artisan test`
- [ ] `docker exec rumo-api-app-1 composer check:debt`
- [ ] Migration nova: `migrate --force` no banco local, e ela roda do zero (`MigrationsTest`)

## Antes de pedir revisão

- [ ] A branch trata de **um** assunto (fases do mesmo PRD contam como um)
- [ ] Ajustes viraram `--fixup` e foram absorvidos (`git rebase -i --autosquash origin/main`)
- [ ] Código novo em `app/` tem teste no mesmo commit, ou o corpo diz onde ele está
- [ ] Variável de ambiente nova está no `.env.example`, no `render.yaml` e no README
- [ ] Mudança no front: branch de mesmo nome no `Rumo`, com PR próprio: <!-- link -->
- [ ] Decisão nova de arquitetura ou produto: ADR no `Rumo/docs/adr` <!-- número -->
