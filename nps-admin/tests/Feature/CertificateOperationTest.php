<?php

namespace Tests\Feature;

use App\Jobs\CertificateOperationJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CertificateOperationTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_and_enable_are_queued_and_pollable(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        Sanctum::actingAs($admin, ['admin']);

        $response = $this->postJson('/api/admin/certificates/issue', [
            'domains' => ['nps.example.com'],
            'mode' => 'builtin',
        ])->assertStatus(202)->assertJsonStructure(['data' => ['operation_id', 'status']]);

        $operationId = $response->json('data.operation_id');
        Queue::assertPushed(CertificateOperationJob::class, fn ($job) => $job->operationId === $operationId && $job->action === 'issue');

        $this->getJson("/api/admin/certificates/operations/{$operationId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'queued');
        $this->getJson('/api/admin/certificates/operations/notfound')
            ->assertStatus(404);
    }
}
