@extends('errors.minimal')

@section('code', '503')
@section('title', 'Serviço indisponível')

@section('message')
    <p>O sistema está em manutenção ou temporariamente indisponível.</p>
    <p>Tente novamente em alguns minutos.</p>
@endsection
