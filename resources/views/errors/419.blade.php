@extends('errors.layout')

@section('title', 'Session expired')
@section('code', '419')
@section('heading', 'That took a little too long')
@section('message')
    Your session expired while the page was open, which is a security measure rather
    than a fault. Go back and try again.
@endsection
