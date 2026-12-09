<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     *
     * @return void
     */
    public function test_the_application_returns_a_successful_response()
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_the_admin_panel_login_renders(): void
    {
        $this->get('/admin/login')->assertOk();
    }

    public function test_work_duration_requires_authentication(): void
    {
        $this->getJson('/api/v1/app/fetch-total-time?date=2026-12-01')
            ->assertUnauthorized();
    }

    public function test_payment_webhook_requires_a_valid_signature(): void
    {
        config(['services.lemonsqueezy.webhook_secret' => 'test-signing-secret']);
        $route = '/api/v1/website/webhooks/lemonsqueezy';
        $payload = '{"meta":{"event_name":"example_event"}}';

        $this->postJson($route, ['meta' => ['event_name' => 'example_event']])->assertForbidden();

        $this->call('POST', $route, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SIGNATURE' => hash_hmac('sha256', $payload, 'test-signing-secret'),
        ], $payload)->assertOk();
    }
}
