@extends('templates/wrapper', [
    'css' => ['body' => 'bg-neutral-900'],
    'bodyClass' => 'venom-auth',
])

@push('styles')
    @include('partials.appearance', [
        'background' => config('appearance.login_background'),
        'overlay' => config('appearance.login_overlay', 70),
        'target' => 'body.venom-auth',
    ])
@endpush

@section('container')
    <div id="app"></div>
@endsection
