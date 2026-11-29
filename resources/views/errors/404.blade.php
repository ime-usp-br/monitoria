@extends('errors.minimal')

@section('code', '404')
@section('title', 'Página não encontrada')

@section('message')
    <p>O endereço acessado não existe ou foi movido.</p>
    <p>Confira o endereço digitado ou use o menu principal.</p>
@endsection
