@extends('errors.minimal')

@section('code', '500')
@section('title', 'Erro interno do servidor')

@section('message')
    <p>Ocorreu um erro inesperado ao processar sua solicitação.</p>
    <p>A equipe técnica foi notificada. Tente novamente mais tarde.</p>
@endsection
