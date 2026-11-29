@extends('errors.minimal')

@section('code', '419')
@section('title', 'Sessão expirada')

@section('message')
    <p>Sua sessão expirou por inatividade ou o formulário perdeu a validade.</p>
    <p>Recarregue a página e envie o formulário novamente.</p>
@endsection
