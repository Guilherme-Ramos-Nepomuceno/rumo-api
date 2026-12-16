@extends('emails.layout')

@section('titulo', 'Seu código do Rumo')

@section('conteudo')
    <p style="margin:0 0 12px;">{{ $change ? 'Para trocar o e-mail da sua conta, use este código:' : 'Para confirmar seu e-mail, use este código:' }}</p>
    <p style="margin:0 0 12px;font-size:32px;font-weight:700;letter-spacing:6px;">{{ $code }}</p>
    <p style="margin:0;">Ele vale por {{ $minutes }} minutos. Se não foi você quem pediu, ignore este e-mail: nada muda na sua conta.</p>
@endsection
