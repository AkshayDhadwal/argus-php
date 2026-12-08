<?php

// Composer runs this file when the app includes vendor/autoload.php, before any of the app's own code: Argus starts
// recording the request here. Nothing is sent before the request ends, when the app's configuration (.env) is loaded.
if (!\defined('ARGUS_APM_REGISTERED')) {
    \define('ARGUS_APM_REGISTERED', true);
    \Argus\Apm\Argus::autoStart();
}
