@extends('errors.minimal')

@section('code', '403')
@section('title', 'Acesso negado')

@section('message')
    <p>Você não tem permissão para acessar esta página.</p>
    <p>Entre com uma conta autorizada ou volte à página inicial.</p>
@endsection
