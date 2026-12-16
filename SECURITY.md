# Segurança

O Rumo guarda a rotina de pessoas reais: tarefas, hábitos, energia do dia e o tempo de cada coisa. Se você achou uma falha, obrigado por avisar, e por avisar em particular.

## Como relatar

Use o relato privado do GitHub: aba **Security**, botão **Report a vulnerability** ([link direto](https://github.com/Guilherme-Ramos-Nepomuceno/rumo-api/security/advisories/new)). Só o mantenedor vê o relato.

**Não abra issue pública**, nem PR com a correção antes de combinar: os dois expõem a falha antes de ela ser corrigida.

Ajuda no relato:

- o que dá para fazer e com qual acesso (sem conta, com conta comum, com um link público);
- os passos ou a requisição que mostram a falha;
- o commit em que ela aparece.

A correção entra num commit normal, e o aviso de segurança no GitHub é publicado depois. Se quiser, seu nome entra nos créditos do aviso.

## O que interessa

- ver ou alterar dados de outra pessoa;
- entrar sem senha, manter a sessão depois do logout ou da troca de senha;
- ver por um link público mais do que a pessoa marcou para mostrar;
- falar com a API sem passar pelo proxy do front, ou forjar o IP que o limite de tentativas usa;
- vazar a chave de IA que a pessoa cadastrou;
- fazer a API chamar um endereço interno ou arbitrário;
- dado pessoal em log, em mensagem de erro ou no histórico do repositório.

## O que fica de fora

- negação de serviço por volume de requisições;
- cabeçalho ausente sem um ataque que dependa dele;
- falhas em serviços de terceiros (provedores de IA, GitHub): relate a eles.

## Como testar

Teste na sua própria instância, rodando localmente como o README descreve, e só com contas suas. Não acesse dados de outras pessoas, mesmo que a falha permita: pare no primeiro sinal e relate.

## Versões

Só a `main` recebe correção.
