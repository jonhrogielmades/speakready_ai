@extends('desktop.layouts.app')
@section('title', ($sessionEndedEarly ?? false) ? 'Session Review' : (($sessionRecord->game_level_id ?? null) ? 'Practice Feedback Review' : 'AI Feedback Review'))

@push('styles')
<link rel="stylesheet" href="{{ asset('css/desktop/user/review.css?v=18') }}" data-page-style="user-review">
<link rel="stylesheet" href="{{ asset('css/user/ai-feedback-page.css?v=1') }}" data-page-style="ai-feedback-page">
@endpush

@section('content')
@include('shared.user.review-content', ['isMobile' => false])
@endsection
