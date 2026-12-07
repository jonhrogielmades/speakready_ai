@extends('mobile.layouts.app')
@section('title', ($sessionEndedEarly ?? false) ? 'Session Review' : (($sessionRecord->game_level_id ?? null) ? 'Practice Feedback Review' : 'AI Feedback Review'))

@push('styles')
<link rel="stylesheet" href="{{ asset('css/mobile/user/review.css?v=21') }}" data-page-style="user-review">
<link rel="stylesheet" href="{{ asset('css/user/ai-feedback-page.css?v=3') }}" data-page-style="ai-feedback-page">
@endpush

@section('content')
@include('shared.user.review-content', ['isMobile' => true])
@endsection
