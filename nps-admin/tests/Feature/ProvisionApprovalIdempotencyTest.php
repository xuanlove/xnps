<?php

namespace Tests\Feature;

use App\Jobs\ProvisionApprovalJob;
use App\Models\Approval;
use App\Models\NpsClient;
use App\Models\NpsServer;
use App\Models\NpsTunnel;
use App\Models\User;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class ProvisionApprovalIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_port_duplicate_target_with_different_remark_is_not_treated_as_existing(): void
    {
        $user = User::factory()->create();
        $server = NpsServer::create([
            'name' => 'idem-nps',
            'api_url' => 'http://nps.test',
            'auth_key' => 'test-auth-key',
            'status' => 'active',
        ]);
        $client = NpsClient::create([
            'server_id' => $server->id,
            'remote_id' => 1,
            'vkey' => 'vkey-1',
            'status' => true,
            'user_id' => $user->id,
        ]);
        $existing = NpsTunnel::create([
            'server_id' => $server->id,
            'remote_id' => 1,
            'client_id' => $client->id,
            'client_remote_id' => 1,
            'port' => 29100,
            'mode' => 'tcp',
            'target' => '127.0.0.1:3000',
            'remark' => 'old',
            'status' => true,
            'run_status' => true,
        ]);
        $created = new NpsTunnel([
            'server_id' => $server->id,
            'remote_id' => 2,
            'client_id' => $client->id,
            'client_remote_id' => 1,
            'port' => 29101,
            'mode' => 'tcp',
            'target' => '127.0.0.1:3000',
            'remark' => 'new',
            'status' => true,
            'run_status' => true,
        ]);
        $created->id = 999;
        $approval = Approval::create([
            'user_id' => $user->id,
            'type' => Approval::TYPE_TUNNEL,
            'payload' => [
                'client_id' => $client->id,
                'mode' => 'tcp',
                'target' => '127.0.0.1:3000',
                'port' => null,
                'remark' => 'new',
            ],
            'status' => Approval::STATUS_APPROVED,
            'operation_key' => (string) Str::uuid(),
        ]);

        $provisioning = Mockery::mock(ProvisioningService::class);
        $provisioning->shouldReceive('createTunnel')->once()->andReturn($created);

        $job = new ProvisionApprovalJob($approval->id);
        $method = new ReflectionMethod(ProvisionApprovalJob::class, 'provisionTunnel');
        $method->setAccessible(true);
        $method->invoke($job, $approval, $provisioning);

        $fresh = $approval->fresh();
        $this->assertSame(Approval::STATUS_PROVISIONED, $fresh->status);
        $this->assertSame(999, $fresh->payload['resource_id']);
        $this->assertNotSame($existing->id, $fresh->payload['resource_id']);
    }
}
