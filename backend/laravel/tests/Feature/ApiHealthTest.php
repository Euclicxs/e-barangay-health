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
}
