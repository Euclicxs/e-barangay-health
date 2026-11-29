<?php
/**
 * Loads configuration from config.local.php (preferred) or config.example.php.
 */

$root = dirname(__DIR__, 2);
$local = $root . '/config.local.php';
$example = $root . '/config.example.php';

$base = require $example;
$override = is_file($local) ? require $local : [];
$config = array_replace_recursive($base, $override);

return $config;
