<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Panel Appearance
    |--------------------------------------------------------------------------
    |
    | These values are overridden at runtime by the settings stored in the
    | database (see SettingsServiceProvider). Both the panel and the login
    | screen support a static image or an animated GIF background.
    |
    */

    'panel_background' => env('APPEARANCE_PANEL_BACKGROUND', ''),
    'login_background' => env('APPEARANCE_LOGIN_BACKGROUND', ''),

    // 0 = fully visible background, 100 = fully covered by the dark overlay.
    'panel_overlay' => env('APPEARANCE_PANEL_OVERLAY', '65'),
    'login_overlay' => env('APPEARANCE_LOGIN_OVERLAY', '70'),
];
