<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_proxy-check', fn (Request $request) => [
            'secure' => $request->isSecure(),
            'ip' => $request->ip(),
            'host' => $request->getHost(),
        ]);
    }

    private function forwarded(): array
    {
        return $this->get('/_proxy-check', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-For' => '203.0.113.7',
            'X-Forwarded-Host' => 'attacker.example',
        ])->json();
    }

    public function test_forwarded_headers_are_ignored_by_default(): void
    {
        config(['trustedproxy.proxies' => null]);

        $this->assertSame(['secure' => false, 'ip' => '127.0.0.1', 'host' => 'localhost'], $this->forwarded());
    }

    public function test_a_trusted_proxy_supplies_scheme_and_address_but_not_host(): void
    {
        config(['trustedproxy.proxies' => '*']);

        $this->assertSame(['secure' => true, 'ip' => '203.0.113.7', 'host' => 'localhost'], $this->forwarded());
    }
}
