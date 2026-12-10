@extends('layouts.app')

@section('title', 'Business Central sale review')

@section('content')
<section class="content">
    <h1>Business Central sale review</h1>
    <p>These submissions may still be processing. Do not retry or release them based only on this screen,
        including when no BC guard is found. Check the BC invoice and payments and involve an administrator.</p>
    <p><a href="{{ route('admin.dashboard') }}">Back to dashboard</a></p>
    <table class="table table-striped">
        <thead><tr><th>Reference</th><th>Cashier ID</th><th>POS status</th><th>Last updated</th></tr></thead>
        <tbody>
        @foreach($guards as $guard)
            <tr>
                <td><a href="{{ route('admin.settings.business-central.sale-review', ['reference' => $guard->posting_key]) }}">{{ $guard->posting_key }}</a></td>
                <td>{{ $guard->user_id }}</td><td>{{ $guard->status }}</td><td>{{ $guard->updated_at }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    @if($selected)
        <h2>Review {{ $selected->posting_key }}</h2>
        @if($bcError)
            <div class="alert alert-danger">{{ $bcError }}</div>
        @else
            <h3>Business Central guard</h3>
            <pre>{{ json_encode($bcStatus, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        @endif
        <h3>Submitted sale details</h3>
        <p>These are submitted values for investigation, not proof of the final POS or BC accounting entries.
            Card details are excluded. Check BC payments separately.</p>
        @if($snapshot !== null)
            <pre>{{ json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        @else
            <p>No saved sale details are available for this reference.</p>
        @endif
    @endif
</section>
@endsection
