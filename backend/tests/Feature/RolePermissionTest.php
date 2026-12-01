<?php

namespace Tests\Feature;

use App\Http\Controllers\KpiController;
use App\Http\Controllers\WorkspaceController;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class RolePermissionTest extends TestCase
{
    use DatabaseTransactions;

    private function seedTenant(): array
    {
        $tenant = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Perm test', 'created_at' => now(), 'updated_at' => now()]);
        $division = (string) Str::uuid();
        DB::table('divisions')->insert(['id' => $division, 'tenant_id' => $tenant, 'name' => 'D', 'created_at' => now(), 'updated_at' => now()]);
        $team = (string) Str::uuid();
        DB::table('teams')->insert(['id' => $team, 'tenant_id' => $tenant, 'division_id' => $division, 'name' => 'Team', 'created_at' => now(), 'updated_at' => now()]);
        return ['tenant' => $tenant, 'division' => $division, 'team' => $team];
    }

    private function user(string $tenant, ?string $team, string $role): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'tenant_id' => $tenant, 'team_id' => $team, 'name' => ucfirst($role), 'email' => $role . '.' . Str::lower(Str::random(8)) . '@example.test', 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
        return $id;
    }

    private function request(string $actor, string $uri, string $method = 'GET', array $params = []): Request
    {
        $request = Request::create($uri, $method, $params);
        $request->attributes->set('principal', DB::table('users')->where('id', $actor)->first());
        $request->attributes->set('request_id', (string) Str::uuid());
        return $request;
    }

    public function test_role_permissions_endpoint_is_admin_only(): void
    {
        $o = $this->seedTenant();
        $manager = $this->user($o['tenant'], $o['team'], 'manager');
        $deny = $this->createTestResponse(app(WorkspaceController::class)->rolePermissions($this->request($manager, '/api/v1/settings/role-permissions')));
        $deny->assertStatus(403);

        $admin = $this->user($o['tenant'], $o['team'], 'admin');
        $ok = $this->createTestResponse(app(WorkspaceController::class)->rolePermissions($this->request($admin, '/api/v1/settings/role-permissions')));
        $ok->assertOk();
        $this->assertTrue($ok->json('data.matrix.supervisor')['kpi.team.view']);
        $this->assertFalse($ok->json('data.matrix.staff')['kpi.team.view']);
    }

    public function test_supervisor_can_view_team_by_default(): void
    {
        $o = $this->seedTenant();
        $sup = $this->user($o['tenant'], $o['team'], 'supervisor');
        $this->user($o['tenant'], $o['team'], 'staff');
        $resp = $this->createTestResponse(app(KpiController::class)->team($this->request($sup, '/api/v1/kpi/team')));
        $resp->assertOk();
    }

    public function test_admin_can_revoke_team_view_for_supervisor(): void
    {
        $o = $this->seedTenant();
        $admin = $this->user($o['tenant'], $o['team'], 'admin');
        $sup = $this->user($o['tenant'], $o['team'], 'supervisor');

        $update = $this->createTestResponse(app(WorkspaceController::class)->updateRolePermission(
            $this->request($admin, '/api/v1/settings/role-permissions', 'PUT', ['role' => 'supervisor', 'permission_key' => 'kpi.team.view', 'allowed' => '0'])));
        $update->assertOk();
        $this->assertFalse($update->json('data.changes')['kpi.team.view']);
        $this->assertDatabaseHas('role_permissions', ['tenant_id' => $o['tenant'], 'role' => 'supervisor', 'permission_key' => 'kpi.team.view', 'allowed' => false]);
        $this->assertDatabaseHas('audit_events', ['tenant_id' => $o['tenant'], 'entity_type' => 'role_permission', 'action' => 'update']);

        $resp = $this->createTestResponse(app(KpiController::class)->team($this->request($sup, '/api/v1/kpi/team')));
        $resp->assertStatus(403);
    }

    public function test_non_admin_cannot_update_permissions(): void
    {
        $o = $this->seedTenant();
        $manager = $this->user($o['tenant'], $o['team'], 'manager');
        $resp = $this->createTestResponse(app(WorkspaceController::class)->updateRolePermission(
            $this->request($manager, '/api/v1/settings/role-permissions', 'PUT', ['role' => 'staff', 'permission_key' => 'kpi.team.view', 'allowed' => '1'])));
        $resp->assertStatus(403);
    }

    public function test_admin_can_change_user_role(): void
    {
        $o = $this->seedTenant();
        $admin = $this->user($o['tenant'], $o['team'], 'admin');
        $staff = $this->user($o['tenant'], $o['team'], 'staff');
        $resp = $this->createTestResponse(app(WorkspaceController::class)->updateUser(
            $this->request($admin, '/api/v1/settings/users/' . $staff, 'PATCH', ['role' => 'supervisor']), $staff));
        $resp->assertOk()->assertJsonPath('data.role', 'supervisor');
        $this->assertDatabaseHas('users', ['id' => $staff, 'role' => 'supervisor', 'token_version' => 1]);
        $this->assertDatabaseHas('audit_events', ['tenant_id' => $o['tenant'], 'entity_type' => 'user', 'entity_id' => $staff, 'action' => 'update']);
    }

    public function test_cannot_change_own_role(): void
    {
        $o = $this->seedTenant();
        $admin = $this->user($o['tenant'], $o['team'], 'admin');
        $resp = $this->createTestResponse(app(WorkspaceController::class)->updateUser(
            $this->request($admin, '/api/v1/settings/users/' . $admin, 'PATCH', ['role' => 'staff']), $admin));
        $resp->assertStatus(409);
    }

    public function test_manager_cannot_promote_to_admin(): void
    {
        $o = $this->seedTenant();
        $manager = $this->user($o['tenant'], $o['team'], 'manager');
        $staff = $this->user($o['tenant'], $o['team'], 'staff');
        $deny = $this->createTestResponse(app(WorkspaceController::class)->updateUser(
            $this->request($manager, '/api/v1/settings/users/' . $staff, 'PATCH', ['role' => 'admin']), $staff));
        $deny->assertStatus(403);
        $ok = $this->createTestResponse(app(WorkspaceController::class)->updateUser(
            $this->request($manager, '/api/v1/settings/users/' . $staff, 'PATCH', ['role' => 'supervisor']), $staff));
        $ok->assertOk()->assertJsonPath('data.role', 'supervisor');
    }

    public function test_disabling_a_permission_cascades_to_dependents(): void
    {
        $o = $this->seedTenant();
        $admin = $this->user($o['tenant'], $o['team'], 'admin');
        // default: supervisor has both view and detail
        $this->assertTrue(Permissions::can($o['tenant'], 'supervisor', 'kpi.team.detail'));

        $resp = $this->createTestResponse(app(WorkspaceController::class)->updateRolePermission(
            $this->request($admin, '/api/v1/settings/role-permissions', 'PUT', ['role' => 'supervisor', 'permission_key' => 'kpi.team.view', 'allowed' => '0'])));
        $resp->assertOk();

        $this->assertFalse(Permissions::can($o['tenant'], 'supervisor', 'kpi.team.view'));
        $this->assertFalse(Permissions::can($o['tenant'], 'supervisor', 'kpi.team.detail'));
        $this->assertDatabaseHas('role_permissions', ['tenant_id' => $o['tenant'], 'role' => 'supervisor', 'permission_key' => 'kpi.team.detail', 'allowed' => false]);
    }

    public function test_enabling_a_permission_cascades_to_prerequisites(): void
    {
        $o = $this->seedTenant();
        $admin = $this->user($o['tenant'], $o['team'], 'admin');
        // default: staff has neither
        $this->assertFalse(Permissions::can($o['tenant'], 'staff', 'kpi.team.view'));

        $resp = $this->createTestResponse(app(WorkspaceController::class)->updateRolePermission(
            $this->request($admin, '/api/v1/settings/role-permissions', 'PUT', ['role' => 'staff', 'permission_key' => 'kpi.team.detail', 'allowed' => '1'])));
        $resp->assertOk();

        $this->assertTrue(Permissions::can($o['tenant'], 'staff', 'kpi.team.view'));
        $this->assertTrue(Permissions::can($o['tenant'], 'staff', 'kpi.team.detail'));
    }
}
