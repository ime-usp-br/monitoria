@extends('errors.minimal')

@section('code', '429')
@section('title', 'Muitas solicitações')

@section('message')
    <p>Você fez muitas solicitações em pouco tempo.</p>
    <p>Aguarde alguns minutos e tente novamente.</p>
@endsection
