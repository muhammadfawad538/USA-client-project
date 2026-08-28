@extends('errors.layout')

@section('title', 'Something went wrong')
@section('code', '500')
@section('heading', 'The vault jammed')
@section('message')
    Something on our side failed, not anything you did. It has been logged and
    somebody will look at it. Try again in a moment.
@endsection
