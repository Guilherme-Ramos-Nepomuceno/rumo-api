@extends('emails.layout')

@section('titulo', 'Seus avisos no Rumo')

@section('conteudo')
    <p style="margin:0 0 12px;">Oi, {{ $name }}. Isto aconteceu nos seus projetos e você ainda não viu:</p>
    <ul style="margin:0 0 12px;padding-left:20px;">
        @foreach ($texts as $text)
            <li style="margin:0 0 6px;">{{ $text }}</li>
        @endforeach
    </ul>
    @if ($more > 0)
        <p style="margin:0 0 12px;">E mais {{ $more }}.</p>
    @endif
    <p style="margin:0 0 20px;">
        <a href="{{ $link }}" style="display:inline-block;background:#c2410c;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:999px;font-weight:600;">Ver os avisos</a>
    </p>
    <p style="margin:0;">Para não receber este resumo, desligue em Configurações, no Rumo.</p>
@endsection
