<?php

// Parte da checagem de débito técnico (ADR-023, no rumo, docs/adr) que o Pint
// e o Larastan não cobrem: marcador TODO/FIXME/HACK/XXX no código. Pendência
// vira issue ou é resolvida no mesmo PR, não fica num comentário.
// Roda no `composer check:debt`, depois do Pint e do Larastan.

$root = dirname(__DIR__);
$dirs = ['app', 'bootstrap', 'config', 'database', 'resources', 'routes', 'scripts', 'tests'];
$self = realpath(__FILE__);
$problems = [];

foreach ($dirs as $dir) {
    if (! is_dir("{$root}/{$dir}")) {
        continue;
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator("{$root}/{$dir}", FilesystemIterator::SKIP_DOTS)
    );
    foreach ($files as $file) {
        $path = $file->getPathname();
        if (! str_ends_with($path, '.php') || str_contains($path, '/cache/') || realpath($path) === $self) {
            continue;
        }
        foreach (file($path) as $i => $line) {
            if (preg_match('/\b(TODO|FIXME|HACK|XXX)\b/', $line)) {
                $problems[] = substr($path, strlen($root) + 1).':'.($i + 1);
            }
        }
    }
}

if ($problems !== []) {
    fwrite(STDERR, 'Marcador de pendência ('.count($problems)."):\n");
    foreach ($problems as $p) {
        fwrite(STDERR, "  - {$p}\n");
    }
    fwrite(STDERR, "\nResolva no mesmo PR ou abra uma issue (ADR-023).\n");
    exit(1);
}

echo "Sem marcadores de pendência.\n";
