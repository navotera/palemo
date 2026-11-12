<?php

namespace Tests\Feature;

use App\Http\Controllers\KpiController;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class KpiTest extends TestCase
{
    use DatabaseTransactions;

    private function seedUser(string $role = 'staff'): array
    {
        $tenant = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'KPI test', 'created_at' => now(), 'updated_at' => now()]);
        $division = (string) Str::uuid();
        DB::table('divisions')->insert(['id' => $division, 'tenant_id' => $tenant, 'name' => 'Delivery', 'created_at' => now(), 'updated_at' => now()]);
        $team = (string) Str::uuid();
        DB::table('teams')->insert(['id' => $team, 'tenant_id' => $tenant, 'division_id' => $division, 'name' => 'Team', 'created_at' => now(), 'updated_at' => now()]);
        $user = (string) Str::uuid();
        DB::table('users')->insert(['id' => $user, 'tenant_id' => $tenant, 'team_id' => $team, 'name' => 'Staff', 'email' => 'staff.'.Str::lower(Str::random(8)).'@example.test', 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
        return ['tenant' => $tenant, 'team' => $team, 'user' => $user];
    }

    private function request(string $actor, string $uri, string $method = 'GET', array $params = [], array $headers = []): Request
    {
        $request = Request::create($uri, $method, $params);
        foreach ($headers as $key => $value) $request->headers->set($key, $value);
        $request->attributes->set('principal', DB::table('users')->where('id', $actor)->first());
        $request->attributes->set('request_id', (string) Str::uuid());
        return $request;
    }

    private function currentWeekId(string $actor): string
    {
        $request = $this->request($actor, '/api/v1/kpi/weeks/current');
        $response = $this->createTestResponse(app(KpiController::class)->currentWeek($request));
        $response->assertOk();
        return $response->json('data.id');
    }

    public function test_create_activity_records_audit_and_appears_in_week(): void
    {
        $ctx = $this->seedUser();
        $weekId = $this->currentWeekId($ctx['user']);

        $request = $this->request($ctx['user'], '/api/v1/kpi/weeks/'.$weekId.'/activities', 'POST', ['name' => 'Design report page'], ['Idempotency-Key' => (string) Str::uuid()]);
        $response = $this->createTestResponse(app(KpiController::class)->createActivity($request, $weekId));

        $response->assertStatus(201)
            ->assertJsonPath('data.name', 'Design report page')
            ->assertJsonPath('data.status', 'not_started');
        $activityId = $response->json('data.id');
        $this->assertDatabaseHas('kpi_activities', ['id' => $activityId, 'tenant_id' => $ctx['tenant'], 'week_id' => $weekId, 'name' => 'Design report page']);
        $this->assertDatabaseHas('audit_events', ['tenant_id' => $ctx['tenant'], 'actor_id' => $ctx['user'], 'entity_type' => 'kpi_activity', 'entity_id' => $activityId, 'action' => 'create']);
    }

    public function test_create_activity_requires_idempotency_key(): void
    {
        $ctx = $this->seedUser();
        $weekId = $this->currentWeekId($ctx['user']);
        $request = $this->request($ctx['user'], '/api/v1/kpi/weeks/'.$weekId.'/activities', 'POST', ['name' => 'No key']);
        $response = $this->createTestResponse(app(KpiController::class)->createActivity($request, $weekId));
        $response->assertStatus(400)->assertJsonPath('errors.0.field', 'Idempotency-Key');
    }

    public function test_idempotent_create_does_not_duplicate(): void
    {
        $ctx = $this->seedUser();
        $weekId = $this->currentWeekId($ctx['user']);
        $key = (string) Str::uuid();

        $first = $this->createTestResponse(app(KpiController::class)->createActivity(
            $this->request($ctx['user'], '/api/v1/kpi/weeks/'.$weekId.'/activities', 'POST', ['name' => 'Once'], ['Idempotency-Key' => $key]), $weekId));
        $first->assertStatus(201);
        $second = $this->createTestResponse(app(KpiController::class)->createActivity(
            $this->request($ctx['user'], '/api/v1/kpi/weeks/'.$weekId.'/activities', 'POST', ['name' => 'Once'], ['Idempotency-Key' => $key]), $weekId));
        $second->assertStatus(200);

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, DB::table('kpi_activities')->where('tenant_id', $ctx['tenant'])->where('week_id', $weekId)->whereNull('deleted_at')->count());
    }

    public function test_cross_tenant_actor_cannot_touch_activity(): void
    {
        $owner = $this->seedUser();
        $weekId = $this->currentWeekId($owner['user']);
        $create = $this->createTestResponse(app(KpiController::class)->createActivity(
            $this->request($owner['user'], '/api/v1/kpi/weeks/'.$weekId.'/activities', 'POST', ['name' => 'Private'], ['Idempotency-Key' => (string) Str::uuid()]), $weekId));
        $activityId = $create->json('data.id');

        $other = $this->seedUser();
        $update = $this->createTestResponse(app(KpiController::class)->updateActivity(
            $this->request($other['user'], '/api/v1/kpi/activities/'.$activityId, 'PATCH', ['name' => 'Hijacked']), $activityId));
        $update->assertStatus(404);
        $history = $this->createTestResponse(app(KpiController::class)->activityHistory(
            $this->request($other['user'], '/api/v1/kpi/activities/'.$activityId.'/history'), $activityId));
        $history->assertStatus(404);
        $this->assertDatabaseHas('kpi_activities', ['id' => $activityId, 'name' => 'Private']);
    }

    public function test_locked_past_week_rejects_edits(): void
    {
        $ctx = $this->seedUser();
        $pastMonday = now()->startOfWeek(Carbon::MONDAY)->subWeek()->toDateString();
        $weekId = (string) Str::uuid();
        DB::table('kpi_weeks')->insert(['id' => $weekId, 'tenant_id' => $ctx['tenant'], 'user_id' => $ctx['user'], 'team_id' => $ctx['team'], 'week_start' => $pastMonday, 'week_end' => Carbon::parse($pastMonday)->addDays(6)->toDateString(), 'goals' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);
        $activityId = (string) Str::uuid();
        DB::table('kpi_activities')->insert(['id' => $activityId, 'tenant_id' => $ctx['tenant'], 'week_id' => $weekId, 'user_id' => $ctx['user'], 'name' => 'Old', 'status' => 'done', 'note' => '', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $update = $this->createTestResponse(app(KpiController::class)->updateActivity(
            $this->request($ctx['user'], '/api/v1/kpi/activities/'.$activityId, 'PATCH', ['name' => 'Edited']), $activityId));
        $update->assertStatus(409)->assertJsonPath('errors.0.code', 'CONFLICT');
        $this->assertDatabaseHas('kpi_activities', ['id' => $activityId, 'name' => 'Old']);
    }

    public function test_checklist_drives_completion(): void
    {
        $ctx = $this->seedUser();
        $weekId = $this->currentWeekId($ctx['user']);
        $activityId = $this->createTestResponse(app(KpiController::class)->createActivity(
            $this->request($ctx['user'], '/api/v1/kpi/weeks/'.$weekId.'/activities', 'POST', ['name' => 'With checklist'], ['Idempotency-Key' => (string) Str::uuid()]), $weekId))->json('data.id');

        $add = $this->createTestResponse(app(KpiController::class)->addChecklist(
            $this->request($ctx['user'], '/api/v1/kpi/activities/'.$activityId.'/checklist', 'POST', ['text' => 'Step one'], ['Idempotency-Key' => (string) Str::uuid()]), $activityId));
        $add->assertStatus(201)->assertJsonPath('data.checklist_total', 1)->assertJsonPath('data.checklist_done', 0);
        $itemId = $add->json('data.checklist.0.id');

        $toggle = $this->createTestResponse(app(KpiController::class)->updateChecklist(
            $this->request($ctx['user'], '/api/v1/kpi/checklist/'.$itemId, 'PATCH', ['is_done' => true]), $itemId));
        $toggle->assertOk()->assertJsonPath('data.checklist_done', 1);

        $week = $this->createTestResponse(app(KpiController::class)->showWeek($this->request($ctx['user'], '/api/v1/kpi/weeks/'.$weekId), $weekId));
        $week->assertOk()->assertJsonPath('data.completion', 100);
    }

    public function test_upload_image_attachment_sniffs_and_stores(): void
    {
        $ctx = $this->seedUser();
        $weekId = $this->currentWeekId($ctx['user']);
        $activityId = $this->createTestResponse(app(KpiController::class)->createActivity(
            $this->request($ctx['user'], '/api/v1/kpi/weeks/'.$weekId.'/activities', 'POST', ['name' => 'Has file'], ['Idempotency-Key' => (string) Str::uuid()]), $weekId))->json('data.id');

        $tmp = tempnam(sys_get_temp_dir(), 'kpi');
        file_put_contents($tmp, "\x89PNG\x0D\x0A\x1A\x0A".str_repeat("\0", 64));
        $file = new UploadedFile($tmp, 'shot.png', 'image/png', null, true);
        $request = $this->request($ctx['user'], '/api/v1/kpi/activities/'.$activityId.'/attachments', 'POST', [], ['Idempotency-Key' => (string) Str::uuid()]);
        $request->files->set('file', $file);
        $response = $this->createTestResponse(app(KpiController::class)->uploadAttachment($request, $activityId));

        $response->assertStatus(201)->assertJsonPath('data.attachment_count', 1);
        $this->assertDatabaseHas('kpi_attachments', ['tenant_id' => $ctx['tenant'], 'activity_id' => $activityId, 'filename' => 'shot.png', 'content_type' => 'image/png']);
        $this->assertDatabaseHas('audit_events', ['tenant_id' => $ctx['tenant'], 'entity_type' => 'kpi_activity', 'entity_id' => $activityId, 'action' => 'attachment_add']);

        $attachmentId = $response->json('data.attachments.0.id');
        $download = $this->createTestResponse(app(KpiController::class)->downloadAttachment($this->request($ctx['user'], '/api/v1/kpi/attachments/'.$attachmentId), $attachmentId));
        $download->assertStatus(200)->assertHeader('Content-Type', 'image/png');
    }

    // --- KPI Tim --------------------------------------------------------------

    private function makeTenantTeam(): array
    {
        $tenant = (string) Str::uuid();
        DB::table('tenants')->insert(['id' => $tenant, 'name' => 'Team KPI test', 'created_at' => now(), 'updated_at' => now()]);
        $division = (string) Str::uuid();
        DB::table('divisions')->insert(['id' => $division, 'tenant_id' => $tenant, 'name' => 'Delivery', 'created_at' => now(), 'updated_at' => now()]);
        $team = (string) Str::uuid();
        DB::table('teams')->insert(['id' => $team, 'tenant_id' => $tenant, 'division_id' => $division, 'name' => 'Team A', 'created_at' => now(), 'updated_at' => now()]);
        return ['tenant' => $tenant, 'division' => $division, 'team' => $team];
    }

    private function makeUser(string $tenant, ?string $team, string $role): string
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'tenant_id' => $tenant, 'team_id' => $team, 'name' => ucfirst($role) . ' ' . substr($id, 0, 4), 'email' => $role . '.' . Str::lower(Str::random(8)) . '@example.test', 'role' => $role, 'created_at' => now(), 'updated_at' => now()]);
        return $id;
    }

    public function test_supervisor_team_view_lists_only_own_team_staff(): void
    {
        $o = $this->makeTenantTeam();
        $sup = $this->makeUser($o['tenant'], $o['team'], 'supervisor');
        $staff1 = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $staff2 = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $team2 = (string) Str::uuid();
        DB::table('teams')->insert(['id' => $team2, 'tenant_id' => $o['tenant'], 'division_id' => $o['division'], 'name' => 'Team B', 'created_at' => now(), 'updated_at' => now()]);
        $outsider = $this->makeUser($o['tenant'], $team2, 'staff');

        $resp = $this->createTestResponse(app(KpiController::class)->team($this->request($sup, '/api/v1/kpi/team')));
        $resp->assertOk();
        $ids = collect($resp->json('data.members'))->pluck('user.id')->all();
        $this->assertContains($staff1, $ids);
        $this->assertContains($staff2, $ids);
        $this->assertNotContains($outsider, $ids);
        $this->assertNotContains($sup, $ids);
    }

    public function test_staff_cannot_access_team_view(): void
    {
        $o = $this->makeTenantTeam();
        $staff = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $resp = $this->createTestResponse(app(KpiController::class)->team($this->request($staff, '/api/v1/kpi/team')));
        $resp->assertStatus(403);
    }

    public function test_admin_team_view_includes_tenant_staff(): void
    {
        $o = $this->makeTenantTeam();
        $admin = $this->makeUser($o['tenant'], $o['team'], 'admin');
        $staff = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $resp = $this->createTestResponse(app(KpiController::class)->team($this->request($admin, '/api/v1/kpi/team')));
        $resp->assertOk();
        $this->assertContains($staff, collect($resp->json('data.members'))->pluck('user.id')->all());
    }

    public function test_supervisor_reads_supervised_week_but_not_outsider(): void
    {
        $o = $this->makeTenantTeam();
        $sup = $this->makeUser($o['tenant'], $o['team'], 'supervisor');
        $staff = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $monday = now()->startOfWeek(Carbon::MONDAY)->toDateString();
        $wid = (string) Str::uuid();
        DB::table('kpi_weeks')->insert(['id' => $wid, 'tenant_id' => $o['tenant'], 'user_id' => $staff, 'team_id' => $o['team'], 'week_start' => $monday, 'week_end' => Carbon::parse($monday)->addDays(6)->toDateString(), 'goals' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('kpi_activities')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $o['tenant'], 'week_id' => $wid, 'user_id' => $staff, 'name' => 'Tugas staff', 'status' => 'done', 'note' => '', 'position' => 0, 'created_at' => now(), 'updated_at' => now()]);

        $ok = $this->createTestResponse(app(KpiController::class)->userWeek($this->request($sup, '/api/v1/kpi/users/' . $staff . '/weeks/' . $wid), $staff, $wid));
        $ok->assertOk()->assertJsonPath('data.activities.0.name', 'Tugas staff');

        $team2 = (string) Str::uuid();
        DB::table('teams')->insert(['id' => $team2, 'tenant_id' => $o['tenant'], 'division_id' => $o['division'], 'name' => 'Team B', 'created_at' => now(), 'updated_at' => now()]);
        $outsider = $this->makeUser($o['tenant'], $team2, 'staff');
        $deny = $this->createTestResponse(app(KpiController::class)->userWeeks($this->request($sup, '/api/v1/kpi/users/' . $outsider . '/weeks'), $outsider));
        $deny->assertStatus(404);
    }

    public function test_supervisor_sets_goals_and_review_for_staff(): void
    {
        $o = $this->makeTenantTeam();
        $sup = $this->makeUser($o['tenant'], $o['team'], 'supervisor');
        $staff = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $monday = now()->startOfWeek(Carbon::MONDAY)->toDateString();
        $wid = (string) Str::uuid();
        DB::table('kpi_weeks')->insert(['id' => $wid, 'tenant_id' => $o['tenant'], 'user_id' => $staff, 'team_id' => $o['team'], 'week_start' => $monday, 'week_end' => Carbon::parse($monday)->addDays(6)->toDateString(), 'goals' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);

        $goals = $this->createTestResponse(app(KpiController::class)->setGoals(
            $this->request($sup, '/api/v1/kpi/users/' . $staff . '/weeks/' . $wid . '/goals', 'PUT', ['goals' => ['Rilis modul A', 'Tutup 5 tiket']]), $staff, $wid));
        $goals->assertOk()->assertJsonPath('data.goals.0', 'Rilis modul A');

        $review = $this->createTestResponse(app(KpiController::class)->setReview(
            $this->request($sup, '/api/v1/kpi/users/' . $staff . '/weeks/' . $wid . '/review', 'PUT', ['rating' => 4, 'comment' => 'Bagus']), $staff, $wid));
        $review->assertOk()->assertJsonPath('data.review.rating', 4)->assertJsonPath('data.review.comment', 'Bagus');
        $this->assertDatabaseHas('kpi_weeks', ['id' => $wid, 'review_rating' => 4, 'review_by' => $sup]);
        $this->assertDatabaseHas('audit_events', ['tenant_id' => $o['tenant'], 'entity_type' => 'kpi_week', 'entity_id' => $wid, 'action' => 'kpi_review']);
    }

    public function test_staff_cannot_set_review_for_others(): void
    {
        $o = $this->makeTenantTeam();
        $staff = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $other = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $monday = now()->startOfWeek(Carbon::MONDAY)->toDateString();
        $wid = (string) Str::uuid();
        DB::table('kpi_weeks')->insert(['id' => $wid, 'tenant_id' => $o['tenant'], 'user_id' => $other, 'team_id' => $o['team'], 'week_start' => $monday, 'week_end' => Carbon::parse($monday)->addDays(6)->toDateString(), 'goals' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);
        $resp = $this->createTestResponse(app(KpiController::class)->setReview(
            $this->request($staff, '/api/v1/kpi/users/' . $other . '/weeks/' . $wid . '/review', 'PUT', ['rating' => 5]), $other, $wid));
        $resp->assertStatus(404);
    }

    public function test_team_task_template_materializes_into_staff_week(): void
    {
        $o = $this->makeTenantTeam();
        $sup = $this->makeUser($o['tenant'], $o['team'], 'supervisor');
        $staff = $this->makeUser($o['tenant'], $o['team'], 'staff');

        $create = $this->createTestResponse(app(KpiController::class)->createTaskTemplate(
            $this->request($sup, '/api/v1/kpi/task-templates', 'POST', [
                'title' => 'Laporan harian', 'target_type' => 'team', 'team_id' => $o['team'], 'default_checklist' => ['Isi laporan'],
            ], ['Idempotency-Key' => (string) Str::uuid()])));
        $create->assertStatus(201)->assertJsonPath('data.title', 'Laporan harian');

        // Staff loads current week -> template becomes an activity.
        $week = $this->createTestResponse(app(KpiController::class)->currentWeek($this->request($staff, '/api/v1/kpi/weeks/current')));
        $week->assertOk();
        $names = collect($week->json('data.activities'))->pluck('name')->all();
        $this->assertContains('Laporan harian', $names);

        // Idempotent: loading again does not duplicate.
        $again = $this->createTestResponse(app(KpiController::class)->currentWeek($this->request($staff, '/api/v1/kpi/weeks/current')));
        $this->assertSame(1, collect($again->json('data.activities'))->where('name', 'Laporan harian')->count());
    }

    public function test_staff_cannot_create_task_template(): void
    {
        $o = $this->makeTenantTeam();
        $staff = $this->makeUser($o['tenant'], $o['team'], 'staff');
        $resp = $this->createTestResponse(app(KpiController::class)->createTaskTemplate(
            $this->request($staff, '/api/v1/kpi/task-templates', 'POST', [
                'title' => 'X', 'target_type' => 'team', 'team_id' => $o['team'],
            ], ['Idempotency-Key' => (string) Str::uuid()])));
        $resp->assertStatus(403);
    }
}
