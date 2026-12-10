<?php
declare(strict_types=1);
require __DIR__.'/wallet.php';
require_once dirname(__DIR__).'/config.php';

$store = new WalletStore();
$admin = ['_id' => str_repeat('c', 24), 'username' => 'Analytics Admin'];
$store->put('admins', $admin);
$settings = ['JWT_SECRET' => 'synthetic-analytics-settings-key', 'analytics' => ['enabled' => true], 'migration' => ['writesEnabled' => true]];
$router = new OMT\Router($store, $settings);
$token = OMT\signToken(['id' => $admin['_id'], 'type' => 'admin'], $settings['JWT_SECRET'], 3600);
$status = '/visitor-analytics/status';
$path = '/visitor-analytics/settings';
check($router->dispatch('GET', $status)[1]['data'] === ['enabled' => true], 'Tracking initially uses the configured behavior');
denied(fn() => $router->dispatch('PUT', $path, [], ['enabled' => false]), 401);
denied(fn() => $router->dispatch('PUT', $path, [], ['enabled' => 'false'], $token), 400);
$router->dispatch('PUT', $path, [], ['enabled' => false], $token);
$router = new OMT\Router($store, $settings);
check($router->dispatch('GET', $status)[1]['data'] === ['enabled' => false], 'OFF persists across router instances');
$before = $store->data;
check($router->dispatch('POST', '/visitor-analytics/track', [], ['ignored' => true])[0] === 204, 'Direct POST performs no work when OFF');
check($store->data === $before, 'Tracking OFF avoids record writes');
denied(fn() => $router->dispatch('GET', '/visitor-analytics/export'), 401);
denied(fn() => $router->dispatch('GET', '/visitor-analytics/export', [], [], $token), 403);
$router->dispatch('PUT', $path, [], ['enabled' => false], $token);
$data = $router->dispatch('GET', $path, [], [], $token)[1]['data'];
check(count($data['history']) === 1 && $data['history'][0]['admin'] === 'Analytics Admin', 'Audit history records the administrator once');
check($router->dispatch('GET', $status)[1]['data'] === ['enabled' => false], 'Public response excludes administrator audit information');
echo "PASS analytics settings: default, admin authorization, validation, persistence, public privacy and no writes when OFF.\n";
