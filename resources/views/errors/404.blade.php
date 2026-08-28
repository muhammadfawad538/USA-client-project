@extends('errors.layout')

@section('title', 'Not found')
@section('code', '404')
@section('heading', 'This shelf is empty')
@section('message')
    We looked through the whole vault and could not find that page. It may have been
    moved, or the link may have a typo in it.
@endsection
@section('secondary')
    <a class="btn btn-quiet" href="{{ url('/picker') }}">Browse the picker</a>
@endsection
