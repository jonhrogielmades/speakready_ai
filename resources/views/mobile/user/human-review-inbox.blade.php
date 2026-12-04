@extends('mobile.layouts.app')
@section('title', 'Review Invitations')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/shared/user/review-invitations.css?v=1') }}" data-page-style="review-invitations">
@endpush
@section('content')
@include('mobile.partials.page-hero-styles')
@include('shared.user.human-review-inbox-content')
@endsection
