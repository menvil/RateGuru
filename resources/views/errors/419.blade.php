@extends('errors.standalone')

@section('code', '419')
@section('title', __('ui.errors.expired_title'))
@section('description', __('ui.errors.expired_description'))

{{-- Back to the page the form was on, drawn afresh with a token that works: only ever a page of this site. --}}
@php($formPage = url()->previous())
@if (str_starts_with($formPage, rtrim(url('/'), '/').'/'))
    @section('action')
        <a href="{{ $formPage }}">{{ __('ui.errors.reload') }}</a>
    @endsection
@endif
