<?php

require __DIR__ . '/../vendor/autoload.php';

// TEST ENVIRONMENT ONLY. Production PHP must have the real intl extension
// (Filament's ->numeric() / ->money() columns need it). Some development PHP
// builds have pdo_sqlite but no intl; this lets the suite render pages there.
if (! extension_loaded('intl')) {
    require __DIR__ . '/Support/intl-shim.php';
}
