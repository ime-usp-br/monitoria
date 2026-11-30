@extends('errors.minimal')

@section('code', '400')
@section('title', 'Requisição inválida')

@section('message')
    <p>O endereço usado para acessar o sistema não é reconhecido.</p>
    <p>Verifique o endereço (URL) e tente novamente.</p>
@endsection
