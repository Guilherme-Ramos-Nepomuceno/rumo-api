<?php

namespace App\Http\Controllers\Api\V1;

use App\Export\DocxWriter;
use App\Export\MarkdownWriter;
use App\Export\ProjectReport;
use App\Http\Controllers\Controller;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Exportar o projeto para Word ou Markdown (ADR-029). A API gera o arquivo,
 * para o mesmo sair do navegador e do terminal. Qualquer membro exporta, e o
 * arquivo só leva o que ele pode ver.
 */
class ProjectExportController extends Controller
{
    private const DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public function show(Request $request, Project $project)
    {
        Gate::authorize('view', $project);
        $data = $request->validate([
            'format' => 'required|in:docx,md',
            'conversation' => 'boolean',
        ]);

        $tz = $this->userTimezone($request);
        $blocks = ProjectReport::build($project, $request->user(), $tz, (bool) ($data['conversation'] ?? false));
        $docx = $data['format'] === 'docx';

        $content = $docx ? DocxWriter::render($blocks, $project->title) : MarkdownWriter::render($blocks);
        $filename = ProjectReport::filename($project, $data['format'], $tz);

        return response($content, 200, [
            'Content-Type' => $docx ? self::DOCX : 'text/markdown; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
