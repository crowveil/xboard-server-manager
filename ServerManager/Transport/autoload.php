<?php

// Dependencies are bundled with isolated namespaces; XBoard's Composer files are untouched.
if (!defined('SERVER_MANAGER_VENDOR_LOADED')) {
    define('SERVER_MANAGER_VENDOR_LOADED', true);
    spl_autoload_register(static function (string $class): void {
        $prefix = 'Plugin\\ServerManager\\Vendor\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }
        $path =
          dirname(__DIR__) .
          '/vendor/' .
          str_replace('\\', '/', substr($class, strlen($prefix))) .
          '.php';
        if (is_file($path)) {
            require $path;
        }
    });
    $bootstrap = dirname(__DIR__) . '/vendor/phpseclib3/bootstrap.php';
    if (is_file($bootstrap)) {
        require_once $bootstrap;
    }
}
