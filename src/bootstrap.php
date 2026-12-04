<?php

declare(strict_types=1);

// No Composer on the device: the few classes are loaded directly.
foreach (['Settings', 'Config', 'Process', 'Log', 'Png', 'Driver', 'PtouchPrint', 'QlRaster', 'QlPrint', 'UnknownDriver', 'Drivers', 'Response', 'Remote', 'Target', 'Targets', 'Session', 'Labels', 'Tar', 'Ssh', 'Setup', 'StaticFiles', 'Api'] as $class) {
    require_once __DIR__ . '/' . $class . '.php';
}
