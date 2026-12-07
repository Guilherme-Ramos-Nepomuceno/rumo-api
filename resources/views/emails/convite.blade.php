@extends('emails.layout')

@section('titulo', 'Convite para um projeto no Rumo')

@section('conteudo')
    <p style="margin:0 0 12px;">{{ $inviter }} convidou você para {{ $owner ? 'cuidar junto do' : 'o' }} projeto <strong>{{ $project }}</strong> no Rumo.</p>
    <p style="margin:0 0 20px;">
        <a href="{{ $link }}" style="display:inline-block;background:#c2410c;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:999px;font-weight:600;">Ver o convite</a>
    </p>
    <p style="margin:0 0 12px;">O convite vale por {{ $days }} dias e só pode ser aceito com este e-mail. Se você ainda não tem conta, dá para criar uma pelo mesmo link.</p>
    <p style="margin:0;">Se não conhece quem convidou, ignore este e-mail.</p>
@endsection
