@extends('emails.layout')

@section('titulo', 'Teste de e-mail')

@section('conteudo')
    <p style="margin:0 0 12px;">Este é um e-mail de teste do Rumo.</p>
    <p style="margin:0;">Se ele chegou, o envio está funcionando. Enviado em {{ $enviadoEm }}.</p>
@endsection
