@extends('errors.layout')

@section('title', 'Not allowed')
@section('code', '403')
@section('heading', 'That door is locked')
@section('message')
    You do not have access to that page. If you think you should, whoever manages
    your account can open it up.
@endsection
