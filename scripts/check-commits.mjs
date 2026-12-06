// Checagem dos commits (ADR-021). Dois modos:
//
//   node scripts/check-commits.mjs [base]          commits de base..HEAD (padrão origin/main).
//                                                  Roda no CI, nos PRs.
//   node scripts/check-commits.mjs --mensagem <arq> só a mensagem que está sendo gravada,
//                                                  com o diff em stage. Roda no hook
//                                                  .githooks/commit-msg.
//
// Falha (o PR não entra):
//   1. assunto fora de `tipo(escopo): resumo`, com tipo da lista e escopo;
//   2. assunto com mais de 72 caracteres ou terminado em ponto;
//   3. fixup!/squash!/amend! esquecido (só no CI: localmente é o caminho certo);
//   4. sem corpo em fix e perf, ou em commit com mais de 100 linhas alteradas.
// Avisa (não bloqueia):
//   5. commit com mais de 400 linhas alteradas;
//   6. feat/fix que muda código em app/ sem teste em tests/ e sem dizer no corpo onde está o teste.
//
// Cópia do rumo/scripts/check-commits.mjs, com as pastas da API (o ADR-021 fica
// no front, em docs/adr): mudar uma é mudar as duas.

import { execFileSync } from "node:child_process"
import { readFileSync } from "node:fs"

const TYPES = ["feat", "fix", "perf", "refactor", "docs", "test", "chore", "ci", "build", "revert", "style"]
const SUBJECT = new RegExp(`^(${TYPES.join("|")})\\(([a-z0-9-]+)\\)!?: \\S.*$`)
const MAX_SUBJECT = 72
const BODY_ABOVE = 100
const WARN_ABOVE = 400
// Data do ADR-021. Commits gravados antes dela não são checados.
const VALID_FROM = "2026-12-06"
// Gerado ou binário: não conta no tamanho.
const IGNORED = [/(^|\/)package-lock\.json$/, /\.lock$/, /\.(png|jpe?g|ico|webp|svg|woff2?)$/]

// "Teste: ..." não está aqui: diz onde está o teste e conta como corpo.
const GIT_TRAILER = /^(Co-Authored-By|Signed-off-by|Reviewed-by|Acked-by|Refs|Closes|Fixes): \S/i

const git = (...args) => execFileSync("git", args, { encoding: "utf8" }).replace(/\r/g, "")

/** Linhas alteradas e arquivos a partir da saída de `--numstat`. */
function sizeOf(numstat) {
  let lines = 0
  const files = []
  for (const row of numstat.split("\n").filter(Boolean)) {
    const [add, del, file] = row.split("\t")
    files.push(file)
    if (add === "-" || IGNORED.some((re) => re.test(file))) continue
    lines += Number(add) + Number(del)
  }
  return { lines, files }
}

/** Corpo sem os trailers do git no fim (Co-Authored-By...) e sem comentários do editor. */
function bodyOf(message) {
  const lines = message.split("\n").filter((l) => !l.startsWith("#"))
  lines.shift()
  while (lines.length && (lines.at(-1).trim() === "" || GIT_TRAILER.test(lines.at(-1)))) lines.pop()
  return lines.join("\n").trim()
}

function check({ message, numstat, local }) {
  const errors = []
  const warnings = []
  const subject = message.split("\n")[0].trim()

  if (/^(fixup|squash|amend)! /.test(subject)) {
    if (!local) errors.push("fixup!/squash! esquecido: rode `git rebase -i --autosquash` antes do merge")
    return { subject, errors, warnings }
  }
  if (/^Merge /.test(subject) || /^Revert "/.test(subject)) return { subject, errors, warnings }

  const match = SUBJECT.exec(subject)
  if (!match) errors.push(`formato \`tipo(escopo): resumo\`; tipos: ${TYPES.join(", ")}`)
  if (subject.length > MAX_SUBJECT) errors.push(`assunto com ${subject.length} caracteres (máximo ${MAX_SUBJECT})`)
  if (subject.endsWith(".")) errors.push("tire o ponto final do assunto")

  const type = match?.[1]
  const body = bodyOf(message)
  const { lines, files } = sizeOf(numstat)
  if (!body && (type === "fix" || type === "perf")) errors.push(`${type} precisa de corpo com a causa`)
  else if (!body && lines > BODY_ABOVE) errors.push(`${lines} linhas alteradas pedem corpo explicando o porquê`)

  if (lines > WARN_ABOVE && body) warnings.push(`${lines} linhas alteradas: dá para dividir por assunto? Se não, diga no corpo por quê`)

  const rule = files.some((f) => /^app\/.*\.php$/.test(f))
  const test = files.some((f) => /^tests\/.*Test\.php$/.test(f))
  if ((type === "feat" || type === "fix") && rule && !test && !/teste/i.test(body)) {
    warnings.push("código em app/ mudou sem teste no commit; se o teste está no front, diga no corpo")
  }
  return { subject, errors, warnings }
}

const ci = process.env.GITHUB_ACTIONS === "true"
const report = (level, sha, subject, msg) => {
  const where = sha ? `${sha} ${subject}` : subject
  if (ci) console.log(`::${level} title=Commit ${sha}::${msg} (${subject})`)
  else console.log(`  ${level === "error" ? "✗" : "!"} ${where}\n      ${msg}`)
}

let failed = false
const args = process.argv.slice(2)

if (args[0] === "--mensagem") {
  // `git commit -v` põe o diff depois da linha de tesoura; ele não é mensagem.
  const message = readFileSync(args[1], "utf8").replace(/\r/g, "").split(/^# -+ >8 -+$/m)[0]
  const r = check({ message, numstat: git("diff", "--cached", "--numstat"), local: true })
  for (const e of r.errors) report("error", "", r.subject, e)
  for (const w of r.warnings) report("warning", "", r.subject, w)
  if (r.errors.length) {
    console.log("\nMensagem não gravada. Regras: CONTRIBUTING.md (ADR-021). Para gravar assim mesmo: --no-verify")
    process.exit(1)
  }
} else {
  const base = args[0] ?? "origin/main"
  const shas = git("rev-list", "--no-merges", "--reverse", `${base}..HEAD`).split("\n").filter(Boolean)
  let older = 0
  for (const sha of shas) {
    const short = sha.slice(0, 7)
    // A regra vale daqui para frente: commit já publicado antes do ADR não é reescrito.
    // Data de quem gravou: um rebase renova a data, e o commit reescrito passa a ser checado.
    if (git("log", "-1", "--format=%cI", sha).trim() < VALID_FROM) {
      older++
      continue
    }
    const r = check({
      message: git("log", "-1", "--format=%B", sha),
      numstat: git("show", "--numstat", "--format=", sha),
      local: false,
    })
    for (const e of r.errors) report("error", short, r.subject, e)
    for (const w of r.warnings) report("warning", short, r.subject, w)
    if (r.errors.length) failed = true
  }
  const skipped = older ? ` (${older} anterior(es) a ${VALID_FROM} fora da checagem)` : ""
  console.log(`\n${shas.length - older} commit(s) checados em ${base}..HEAD${skipped}${failed ? ", com erro" : ""}.`)
}

process.exit(failed ? 1 : 0)
