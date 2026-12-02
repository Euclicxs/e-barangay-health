<?php

namespace Tests\Feature;

use Tests\TestCase;

class ApiHealthTest extends TestCase
{
    public function test_api_health_reports_the_laravel_service(): void
    {
        $this->getJson('/api/health')
            ->assertOk()
            ->assertExactJson([
                'ok' => true,
                'service' => 'laravel',
            ]);
    }

    public function test_api_cors_allows_configured_local_browser_origins_with_credentials(): void
    {
        $this->withHeaders([
            'Origin' => 'http://127.0.0.1',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'content-type,x-csrf-token',
        ])->options('/api/auth/login')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://127.0.0.1')
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertHeader('Access-Control-Allow-Methods', 'POST')
            ->assertHeader('Access-Control-Allow-Headers', 'content-type,x-csrf-token');
    }
}
