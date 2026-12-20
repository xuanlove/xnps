<?php

namespace Tests\Feature;

use App\Models\NpsServer;
use App\Services\Provisioning\ProvisioningException;
use App\Services\Provisioning\ProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P2-3：端口池一次查询已占用端口，自动分配不重复且排除保留端口。
 */
class PortPoolTest extends TestCase
{
    use RefreshDatabase;

    public function test_auto_allocate_skips_reserved_and_allocated_ports(): void
    {
        $server = $this->server();
        $service = app(ProvisioningService::class);
        $range = [[20000, 20005]];

        $first = $service->holdPort($server, null, $range, [20000]);
        $this->assertNotSame(20000, $first);

        $second = $service->holdPort($server, null, $range, [20000]);
        $this->assertNotSame($first, $second);

        $this->assertDatabaseHas('port_allocations', ['server_id' => $server->id, 'port' => $first]);
        $this->assertDatabaseHas('port_allocations', ['server_id' => $server->id, 'port' => $second]);
    }

    public function test_preferred_port_conflict_throws(): void
    {
        $server = $this->server();
        $service = app(ProvisioningService::class);

        $service->holdPort($server, 21000);

        $this->expectException(ProvisioningException::class);
        $service->holdPort($server, 21000);
    }

    public function test_parse_allow_ports_ranges(): void
    {
        $this->assertSame(
            [[9001, 9009], [10001, 10001], [11000, 12000]],
            ProvisioningService::parseAllowPorts('9001-9009, 10001, 11000-12000'),
        );
        $this->assertSame([[1, 65535]], ProvisioningService::parseAllowPorts('0-70000'));
        $this->assertSame([], ProvisioningService::parseAllowPorts('bad, 99999-100000, -'));
    }

    public function test_auto_allocate_stays_within_allow_ranges(): void
    {
        $server = $this->server();
        $service = app(ProvisioningService::class);

        for ($i = 0; $i < 2; $i++) {
            $port = $service->holdPort($server, null, [[29100, 29102]], [29100]);
            $this->assertContains($port, [29101, 29102]);
        }
    }

    private function server(): NpsServer
    {
        return NpsServer::create([
            'name' => 'port-pool-test',
            'api_url' => 'http://nps.test',
            'auth_key' => 'test-auth-key',
            'bridge_type' => 'tcp',
            'bridge_port' => 8024,
            'status' => 'active',
        ]);
    }
}
