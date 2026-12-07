@extends('layouts.app', ['force_standard_layout' => true])

@section('title', 'Business Central')

@section('content')
<section class="content">
    <div class="alert alert-danger" role="alert">
        <strong>Business Central</strong>: {{ $message }}
    </div>
    <a class="btn btn-default" href="{{ action([\App\Http\Controllers\HomeController::class, 'index']) }}">
        @lang('messages.go_back')
    </a>
</section>
@endsection
