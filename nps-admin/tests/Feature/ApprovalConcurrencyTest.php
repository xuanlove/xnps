<?php

namespace Tests\Feature;

use App\Jobs\ProvisionApprovalJob;
use App\Models\Approval;
use App\Models\Plan;
use App\Models\PlanSubscription;
use App\Models\User;
use App\Services\Portal\ApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * L9：审批状态用条件更新，双击/并发通过只允许一次。
 */
class ApprovalConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    public function test_double_approve_only_succeeds_once(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $approval = Approval::create([
            'user_id' => $user->id,
            'type' => Approval::TYPE_CLIENT,
            'payload' => ['server_id' => 1],
            'status' => Approval::STATUS_SUBMITTED,
            'operation_key' => (string) Str::uuid(),
        ]);

        $service = app(ApprovalService::class);
        $service->approve($approval, $user);

        Queue::assertPushed(ProvisionApprovalJob::class, 1);
        $this->assertSame(Approval::STATUS_APPROVED, $approval->fresh()->status);

        try {
            $service->approve($approval, $user);
            $this->fail('second approve should be rejected');
        } catch (\DomainException) {
            // expected
        }

        Queue::assertPushed(ProvisionApprovalJob::class, 1);
    }

    public function test_tunnel_quota_does_not_count_current_approval(): void
    {
        $user = User::factory()->create();
        $plan = Plan::create([
            'name' => 'quota-1',
            'monthly_fee_cents' => 0,
            'max_tunnels' => 1,
            'monthly_flow_mb' => 0,
        ]);
        PlanSubscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'started_at' => now(),
            'status' => 'active',
        ]);
        $approval = Approval::create([
            'user_id' => $user->id,
            'type' => Approval::TYPE_TUNNEL,
            'payload' => ['client_id' => 1, 'mode' => 'tcp', 'target' => '127.0.0.1:80'],
            'status' => Approval::STATUS_SUBMITTED,
            'operation_key' => (string) Str::uuid(),
        ]);

        $service = app(ApprovalService::class);
        $this->assertTrue($service->withinTunnelQuota($user, $approval->id), 'last slot should be usable by current approval');
        $this->assertFalse($service->withinTunnelQuota($user), 'without exclusion, pending includes current approval');
    }
}
