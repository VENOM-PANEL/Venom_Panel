@php
    $appearanceBackground = trim((string) ($background ?? ''));
    $appearanceOverlay = max(0, min(100, (int) ($overlay ?? 65)));
    $appearanceAlpha = number_format($appearanceOverlay / 100, 2, '.', '');
    $appearanceTarget = $target ?? 'body';
@endphp
@if($appearanceBackground !== '')
    <style>
        {{ $appearanceTarget }} {
            background-image: linear-gradient(rgba(8, 13, 11, {{ $appearanceAlpha }}), rgba(8, 13, 11, {{ $appearanceAlpha }})), url({!! json_encode($appearanceBackground, JSON_UNESCAPED_SLASHES) !!}) !important;
            background-size: cover !important;
            background-position: center center !important;
            background-repeat: no-repeat !important;
            background-attachment: fixed !important;
        }
    </style>
@endif
