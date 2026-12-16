<?php

namespace App\Export;

use RuntimeException;
use ZipArchive;

/**
 * O relatório do projeto como .docx (ADR-029), escrito à mão em OpenXML: um
 * documento com estilos de título, parágrafo, texto de apoio e lista. Sem
 * biblioteca de terceiros: só o ZipArchive do PHP, e todo texto passa pelo
 * escape de XML.
 */
final class DocxWriter
{
    /** @param  list<array{0: string, 1: string, 2?: int}>  $blocks */
    public static function render(array $blocks, string $title): string
    {
        $path = tempnam(sys_get_temp_dir(), 'rumo-docx-');
        if ($path === false) {
            throw new RuntimeException('Não foi possível criar o arquivo temporário.');
        }

        try {
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Não foi possível montar o .docx.');
            }
            $zip->addFromString('[Content_Types].xml', self::contentTypes());
            $zip->addFromString('_rels/.rels', self::rootRels());
            $zip->addFromString('docProps/core.xml', self::core($title));
            $zip->addFromString('word/_rels/document.xml.rels', self::documentRels());
            $zip->addFromString('word/styles.xml', self::styles());
            $zip->addFromString('word/document.xml', self::document($blocks));
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            @unlink($path);
        }
    }

    /** @param  list<array{0: string, 1: string, 2?: int}>  $blocks */
    private static function document(array $blocks): string
    {
        $body = '';
        foreach ($blocks as $block) {
            [$kind, $text] = $block;
            $level = $block[2] ?? 0;
            $body .= match ($kind) {
                'title' => self::paragraph($text, 'Title'),
                'h1' => self::paragraph($text, 'Heading1'),
                'h2' => self::paragraph($text, 'Heading2'),
                'muted' => self::paragraph($text, 'Muted'),
                'li' => self::paragraph(($level > 0 ? '– ' : '• ').$text, $level > 0 ? 'ListLevel2' : 'ListLevel1'),
                default => self::paragraph($text, 'Normal'),
            };
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:body>'.$body
            .'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/></w:sectPr>'
            .'</w:body></w:document>';
    }

    /** Um parágrafo; quebra de linha no texto vira quebra dentro dele. */
    private static function paragraph(string $text, string $style): string
    {
        $runs = collect(preg_split('/\R/u', $text) ?: [''])
            ->map(fn (string $line) => '<w:t xml:space="preserve">'.self::xml($line).'</w:t>')
            ->implode('<w:br/>');

        return '<w:p><w:pPr><w:pStyle w:val="'.$style.'"/></w:pPr><w:r>'.$runs.'</w:r></w:p>';
    }

    /** Escapa para XML e tira os caracteres de controle que o Word recusa. */
    private static function xml(string $text): string
    {
        $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function styles(): string
    {
        $style = fn (string $id, string $name, string $ppr, string $rpr) => '<w:style w:type="paragraph" w:styleId="'.$id.'">'
            .'<w:name w:val="'.$name.'"/><w:basedOn w:val="Normal"/><w:qFormat/>'
            .'<w:pPr>'.$ppr.'</w:pPr><w:rPr>'.$rpr.'</w:rPr></w:style>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            .'<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri"/>'
            .'<w:sz w:val="22"/><w:lang w:val="pt-BR"/></w:rPr></w:rPrDefault>'
            .'<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults>'
            .'<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>'
            .$style('Title', 'Title', '<w:spacing w:after="160"/>', '<w:b/><w:sz w:val="44"/>')
            .$style('Heading1', 'heading 1', '<w:keepNext/><w:spacing w:before="360" w:after="120"/><w:outlineLvl w:val="0"/>', '<w:b/><w:sz w:val="30"/>')
            .$style('Heading2', 'heading 2', '<w:keepNext/><w:spacing w:before="240" w:after="80"/><w:outlineLvl w:val="1"/>', '<w:b/><w:sz w:val="24"/>')
            .$style('Muted', 'Texto de apoio', '<w:spacing w:after="60"/>', '<w:color w:val="6B7280"/><w:sz w:val="18"/>')
            .$style('ListLevel1', 'Lista', '<w:spacing w:after="60"/><w:ind w:left="284" w:hanging="284"/>', '')
            .$style('ListLevel2', 'Lista 2', '<w:spacing w:after="40"/><w:ind w:left="680" w:hanging="284"/>', '<w:color w:val="4B5563"/><w:sz w:val="20"/>')
            .'</w:styles>';
    }

    private static function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            .'<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .'</Types>';
    }

    private static function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'</Relationships>';
    }

    private static function documentRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>';
    }

    private static function core(string $title): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            .'<dc:title>'.self::xml($title).'</dc:title><dc:creator>Rumo</dc:creator>'
            .'<dcterms:created xsi:type="dcterms:W3CDTF">'.gmdate('Y-m-d\TH:i:s\Z').'</dcterms:created>'
            .'</cp:coreProperties>';
    }
}
