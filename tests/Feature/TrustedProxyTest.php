<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('_proxy-check', fn (Request $request) => [
        'secure' => $request->isSecure(),
        'ip' => $request->ip(),
        'url' => url('/i/abc'),
    ]);
});

$forwarded = [
    'X-Forwarded-For' => '203.0.113.9',
    'X-Forwarded-Proto' => 'https',
    'X-Forwarded-Host' => 'rsvp.example.com',
    'X-Forwarded-Port' => '443',
];

test('a configured proxy\'s forwarded headers are believed', function () use ($forwarded) {
    config(['trustedproxy.proxies' => '192.168.1.246']);

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.246'])
        ->get('/_proxy-check', $forwarded)
        ->assertExactJson(['secure' => true, 'ip' => '203.0.113.9', 'url' => 'https://rsvp.example.com/i/abc']);
});

test('forwarded headers from anyone else are ignored', function () use ($forwarded) {
    config(['trustedproxy.proxies' => '192.168.1.246']);

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->get('/_proxy-check', $forwarded)
        ->assertJson(['secure' => false, 'ip' => '198.51.100.7']);
});

test('with no proxy configured, forwarded headers are ignored', function () use ($forwarded) {
    expect(config('trustedproxy.proxies'))->toBeNull();

    $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.246'])
        ->get('/_proxy-check', $forwarded)
        ->assertJson(['secure' => false, 'ip' => '192.168.1.246']);
});
