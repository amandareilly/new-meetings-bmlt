<?php

/**
 * PSR-4 style autoloader for the NewMeetings\ namespace, mapped to src/.
 *
 * This file makes no WordPress calls, so the unit bootstrap and uninstall.php can require it
 * without WordPress loaded.
 */

spl_autoload_register(function (string $class): void {
    $prefix = 'NewMeetings\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $path = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});
