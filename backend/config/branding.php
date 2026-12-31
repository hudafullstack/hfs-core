<?php

return [

    /*
     * The panel's own branding, fixed here. A white label comes from Central, for servers connected to it
     * ({@see App\Services\Central\PanelBranding}); there is no setting for it on the server.
     *
     * The one place exempt from WhiteLabelTest, so the only place for the product's name.
     */
    'name' => 'HFS Core',

    'logo' => '/brand/hfs-core-horizontal-light.svg',

    'logo_dark' => '/brand/hfs-core-horizontal-dark.svg',

    'icon' => '/brand/hfs-core-mark-light.svg',

    'icon_dark' => '/brand/hfs-core-mark-dark.svg',

    'favicon' => '/brand/hfs-core-favicon.svg',

    'primary_color' => '#35B87A',

];
