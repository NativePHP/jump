<?php

// Overrides for nativephp/mobile-ota. Every other key comes from the
// plugin's own config, merged under this one.
return [
    // Check and download updates in the background on each launch, with
    // nothing on screen. A downloaded update applies on the next launch.
    'mode' => env('NATIVEPHP_OTA_MODE', 'silent'),
];
