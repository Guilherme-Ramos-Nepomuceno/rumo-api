<?php

namespace App\Export;

/**
 * O relatório do projeto em Markdown (ADR-029), para colar num repositório
 * ou num wiki. O texto de quem escreveu não vira marcação: começo de linha
 * que seria título, lista ou citação e o "<" saem escapados.
 */
final class MarkdownWriter
{
    /** @param  list<array{0: string, 1: string, 2?: int}>  $blocks */
    public static function render(array $blocks): string
    {
        $out = [];
        $previous = null;

        foreach ($blocks as $block) {
            [$kind, $text] = $block;
            $level = $block[2] ?? 0;
            $text = self::escape($text);

            // Lista seguida fica junta; o resto ganha uma linha em branco antes
            if ($out !== [] && ! ($kind === 'li' && $previous === 'li')) {
                $out[] = '';
            }

            $out[] = match ($kind) {
                'title' => '# '.$text,
                'h1' => '## '.$text,
                'h2' => '### '.$text,
                'muted' => '_'.$text.'_',
                'li' => str_repeat('  ', $level).'- '.str_replace("\n", "\n".str_repeat('  ', $level + 1), $text),
                default => str_replace("\n", "  \n", $text),
            };
            $previous = $kind;
        }

        return implode("\n", $out)."\n";
    }

    private static function escape(string $text): string
    {
        $text = str_replace(['\\', '<'], ['\\\\', '&lt;'], $text);

        return (string) preg_replace('/^(\s*)([#>*+-]|\d+[.)])(\s)/mu', '$1\\\\$2$3', $text);
    }
}
