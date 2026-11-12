<?php

namespace App\Http\Controllers;

use App\Support\ApiResponse;
use App\Support\Permissions;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Weekly KPI (core): a staff member's own weekly plan, its activities, their
 * checklist items, and file attachments. Every query is tenant-scoped and scoped
 * to the authenticated actor (own KPI). Writes are only allowed on the current
 * week; past weeks are locked. Supervisor features (goals, review, edit-approval)
 * are a later pass per specs/kpi-prd.md.
 */
class KpiController extends Controller
{
    use ApiResponse;

    private const STATUSES = ['not_started', 'in_progress', 'done', 'blocked', 'postponed'];
    private const MIMES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    private function user(Request $request): object { return $request->attributes->get('principal'); }
    private function tenant(Request $request): string { return $this->user($request)->tenant_id; }

    private function currentMonday(): string
    {
        return now()->startOfWeek(Carbon::MONDAY)->toDateString();
    }

    // --- idempotency (same pattern as ProjectTemplateController) ---------------

    private function key(Request $request): ?string
    {
        $key = trim((string) $request->header('Idempotency-Key'));
        return $key !== '' && strlen($key) <= 200 ? $key : null;
    }

    private function replay(Request $request, string $key, string $path): mixed
    {
        $existing = DB::table('user_idempotency_keys')
            ->where('tenant_id', $this->tenant($request))
            ->where('user_id', $this->user($request)->id)
            ->where('key', $key)
            ->where('expires_at', '>', now())
            ->first();
        if (!$existing) return null;
        if ($existing->command_path !== $path) return $this->fail($request, 'CONFLICT', 'Idempotency-Key was already used for another command', 409, 'Idempotency-Key');
        // Per specs/02-api-specification.md §4: a replayed request returns the stored body
        // with HTTP 200 (not a duplicate 201).
        return $this->ok($request, json_decode($existing->response_snapshot_json, true), 200);
    }

    private function remember(Request $request, string $key, string $path, array $data, int $status = 200): void
    {
        DB::table('user_idempotency_keys')->insert([
            'tenant_id' => $this->tenant($request), 'user_id' => $this->user($request)->id,
            'key' => $key, 'command_path' => $path, 'request_hash' => hash('sha256', $path),
            'response_status' => $status, 'response_snapshot_json' => json_encode($data),
            'created_at' => now(), 'expires_at' => now()->addDay(),
        ]);
    }

    // --- audit ----------------------------------------------------------------

    private function audit(Request $request, string $action, string $entityId, ?array $after = null, ?array $before = null): void
    {
        DB::table('audit_events')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant($request), 'actor_id' => $this->user($request)->id,
            'actor_source' => 'user', 'action' => $action, 'entity_type' => 'kpi_activity', 'entity_id' => $entityId,
            'before_json' => $before !== null ? json_encode($before) : null,
            'after_json' => $after !== null ? json_encode($after) : null,
            'request_id' => $request->attributes->get('request_id'), 'created_at' => now(),
        ]);
    }

    // --- context loaders (tenant + owner scoped) ------------------------------

    private function activityContext(Request $request, string $activityId): ?object
    {
        return DB::table('kpi_activities as a')
            ->join('kpi_weeks as w', function ($join) {
                $join->on('w.id', '=', 'a.week_id')->on('w.tenant_id', '=', 'a.tenant_id');
            })
            ->where('a.tenant_id', $this->tenant($request))
            ->where('a.user_id', $this->user($request)->id)
            ->where('a.id', $activityId)->whereNull('a.deleted_at')
            ->select('a.*', 'w.week_start')->first();
    }

    private function checklistContext(Request $request, string $itemId): ?object
    {
        return DB::table('kpi_checklist_items as c')
            ->join('kpi_activities as a', function ($join) {
                $join->on('a.id', '=', 'c.activity_id')->on('a.tenant_id', '=', 'c.tenant_id');
            })
            ->join('kpi_weeks as w', function ($join) {
                $join->on('w.id', '=', 'a.week_id')->on('w.tenant_id', '=', 'a.tenant_id');
            })
            ->where('c.tenant_id', $this->tenant($request))
            ->where('a.user_id', $this->user($request)->id)
            ->where('c.id', $itemId)->whereNull('c.deleted_at')->whereNull('a.deleted_at')
            ->select('c.*', 'w.week_start')->first();
    }

    private function attachmentContext(Request $request, string $attachmentId): ?object
    {
        return DB::table('kpi_attachments as f')
            ->join('kpi_activities as a', function ($join) {
                $join->on('a.id', '=', 'f.activity_id')->on('a.tenant_id', '=', 'f.tenant_id');
            })
            ->join('kpi_weeks as w', function ($join) {
                $join->on('w.id', '=', 'a.week_id')->on('w.tenant_id', '=', 'a.tenant_id');
            })
            ->where('f.tenant_id', $this->tenant($request))
            ->where('a.user_id', $this->user($request)->id)
            ->where('f.id', $attachmentId)->whereNull('f.deleted_at')->whereNull('a.deleted_at')
            ->select('f.*', 'w.week_start')->first();
    }

    private function locked(object $context): bool
    {
        return (string) $context->week_start !== $this->currentMonday();
    }

    // --- ensure current week --------------------------------------------------

    private function ensureCurrentWeek(Request $request): string
    {
        $tenant = $this->tenant($request);
        $uid = $this->user($request)->id;
        $monday = $this->currentMonday();
        $existing = DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('user_id', $uid)->where('week_start', $monday)->value('id');
        if ($existing) {
            $this->materializeTemplates($request, $uid, $existing);
            return $existing;
        }
        $id = (string) Str::uuid();
        $end = Carbon::parse($monday)->addDays(6)->toDateString();
        try {
            DB::table('kpi_weeks')->insert([
                'id' => $id, 'tenant_id' => $tenant, 'user_id' => $uid, 'team_id' => $this->user($request)->team_id ?? null,
                'week_start' => $monday, 'week_end' => $end, 'goals' => json_encode([]), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Unique (tenant_id, user_id, week_start) — a concurrent request created it first.
            $id = (string) DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('user_id', $uid)->where('week_start', $monday)->value('id');
        }
        $this->materializeTemplates($request, $uid, $id);
        return $id;
    }

    /** Copy active task templates targeting $userId into that user's week (idempotent). */
    private function materializeTemplates(Request $request, string $userId, string $weekId): void
    {
        $tenant = $this->tenant($request);
        $teamId = DB::table('users')->where('tenant_id', $tenant)->where('id', $userId)->value('team_id');
        $templates = DB::table('kpi_task_templates')
            ->where('tenant_id', $tenant)->where('is_active', true)->whereNull('deleted_at')
            ->where(function ($q) use ($teamId, $tenant, $userId) {
                $q->where(function ($t) use ($teamId) {
                    if ($teamId) $t->where('target_type', 'team')->where('team_id', $teamId);
                    else $t->whereRaw('1 = 0');
                })->orWhere(function ($t) use ($tenant, $userId) {
                    $t->where('target_type', 'users')->whereIn('id', function ($s) use ($tenant, $userId) {
                        $s->select('template_id')->from('kpi_task_template_targets')->where('tenant_id', $tenant)->where('user_id', $userId);
                    });
                });
            })->get();
        if ($templates->isEmpty()) return;
        $existing = array_flip(DB::table('kpi_activities')->where('tenant_id', $tenant)->where('week_id', $weekId)->whereNotNull('source_template_id')->pluck('source_template_id')->all());
        $pos = (int) (DB::table('kpi_activities')->where('tenant_id', $tenant)->where('week_id', $weekId)->max('position') ?? -1);
        foreach ($templates as $tpl) {
            if (isset($existing[$tpl->id])) continue;
            $pos++;
            $aid = (string) Str::uuid();
            try {
                DB::table('kpi_activities')->insert([
                    'id' => $aid, 'tenant_id' => $tenant, 'week_id' => $weekId, 'user_id' => $userId,
                    'name' => $tpl->title, 'status' => 'not_started', 'note' => $tpl->note ?? '',
                    'position' => $pos, 'source_template_id' => $tpl->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                continue; // unique (week, source_template) — already materialized concurrently
            }
            $checklist = is_string($tpl->default_checklist) ? (json_decode($tpl->default_checklist, true) ?: []) : (($tpl->default_checklist ?? []) ?: []);
            $i = 0;
            foreach (array_values(array_filter(array_map(fn ($x) => trim((string) $x), $checklist), fn ($x) => $x !== '')) as $text) {
                DB::table('kpi_checklist_items')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'activity_id' => $aid, 'text' => $text, 'is_done' => false, 'position' => $i++, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }

    // --- serializers ----------------------------------------------------------

    private function weekData(Request $request, object $week, bool $withActivities = false): array
    {
        $tenant = $this->tenant($request);
        $editable = (string) $week->week_start === $this->currentMonday();
        $activities = DB::table('kpi_activities')->where('tenant_id', $tenant)->where('week_id', $week->id)
            ->whereNull('deleted_at')->orderBy('position')->orderBy('created_at')->get();
        $ids = $activities->pluck('id')->all();

        $checklistByActivity = [];
        $checklistCounts = [];
        $attachmentByActivity = [];
        $attachmentCounts = [];
        if ($ids) {
            foreach (DB::table('kpi_checklist_items')->where('tenant_id', $tenant)->whereIn('activity_id', $ids)
                ->whereNull('deleted_at')->orderBy('position')->orderBy('created_at')->get() as $item) {
                $checklistByActivity[$item->activity_id][] = ['id' => $item->id, 'text' => $item->text, 'is_done' => (bool) $item->is_done, 'position' => (int) $item->position];
                $checklistCounts[$item->activity_id] ??= ['total' => 0, 'done' => 0];
                $checklistCounts[$item->activity_id]['total']++;
                if ($item->is_done) $checklistCounts[$item->activity_id]['done']++;
            }
            foreach (DB::table('kpi_attachments')->where('tenant_id', $tenant)->whereIn('activity_id', $ids)
                ->whereNull('deleted_at')->orderByDesc('created_at')->get() as $att) {
                $attachmentByActivity[$att->activity_id][] = ['id' => $att->id, 'filename' => $att->filename, 'content_type' => $att->content_type, 'size_bytes' => (int) $att->size_bytes, 'uploaded_by' => $att->uploaded_by, 'created_at' => $att->created_at];
                $attachmentCounts[$att->activity_id] = ($attachmentCounts[$att->activity_id] ?? 0) + 1;
            }
        }

        $totalItems = array_sum(array_column($checklistCounts, 'total'));
        $doneItems = array_sum(array_column($checklistCounts, 'done'));
        if ($totalItems > 0) {
            $completion = (int) round($doneItems / $totalItems * 100);
        } else {
            $doneActivities = $activities->where('status', 'done')->count();
            $completion = $activities->count() ? (int) round($doneActivities / $activities->count() * 100) : 0;
        }

        $data = [
            'id' => $week->id,
            'week_start' => $week->week_start,
            'week_end' => $week->week_end,
            'status' => $editable ? 'active' : 'locked',
            'editable' => $editable,
            'goals' => is_string($week->goals) ? (json_decode($week->goals, true) ?: []) : (($week->goals ?? []) ?: []),
            'activity_count' => $activities->count(),
            'done_count' => $activities->where('status', 'done')->count(),
            'completion' => $completion,
            'review' => $this->reviewData($request, $week),
        ];
        if ($withActivities) {
            $data['activities'] = $activities->map(fn ($a) => [
                'id' => $a->id, 'week_id' => $a->week_id, 'name' => $a->name, 'status' => $a->status,
                'note' => $a->note, 'position' => (int) $a->position,
                'checklist_total' => $checklistCounts[$a->id]['total'] ?? 0,
                'checklist_done' => $checklistCounts[$a->id]['done'] ?? 0,
                'attachment_count' => $attachmentCounts[$a->id] ?? 0,
                'checklist' => $checklistByActivity[$a->id] ?? [],
                'attachments' => $attachmentByActivity[$a->id] ?? [],
                'created_at' => $a->created_at, 'updated_at' => $a->updated_at,
            ])->values()->all();
        }
        return $data;
    }

    private function reviewData(Request $request, object $week): ?array
    {
        if (($week->review_rating ?? null) === null) return null;
        $name = $week->review_by
            ? DB::table('users')->where('tenant_id', $this->tenant($request))->where('id', $week->review_by)->value('name')
            : null;
        return [
            'by' => $week->review_by,
            'by_name' => $name,
            'rating' => (int) $week->review_rating,
            'comment' => $week->review_comment ?? '',
            'at' => $week->reviewed_at,
        ];
    }

    private function activityDetail(Request $request, string $activityId): array
    {
        $tenant = $this->tenant($request);
        $a = DB::table('kpi_activities')->where('tenant_id', $tenant)->where('id', $activityId)->first();
        $checklist = DB::table('kpi_checklist_items')->where('tenant_id', $tenant)->where('activity_id', $activityId)
            ->whereNull('deleted_at')->orderBy('position')->orderBy('created_at')->get();
        $attachments = DB::table('kpi_attachments')->where('tenant_id', $tenant)->where('activity_id', $activityId)
            ->whereNull('deleted_at')->orderByDesc('created_at')->get();
        return [
            'id' => $a->id, 'week_id' => $a->week_id, 'name' => $a->name, 'status' => $a->status, 'note' => $a->note,
            'position' => (int) $a->position,
            'checklist_total' => $checklist->count(), 'checklist_done' => $checklist->where('is_done', true)->count(),
            'attachment_count' => $attachments->count(),
            'checklist' => $checklist->map(fn ($c) => ['id' => $c->id, 'text' => $c->text, 'is_done' => (bool) $c->is_done, 'position' => (int) $c->position])->values()->all(),
            'attachments' => $attachments->map(fn ($x) => ['id' => $x->id, 'filename' => $x->filename, 'content_type' => $x->content_type, 'size_bytes' => (int) $x->size_bytes, 'uploaded_by' => $x->uploaded_by, 'created_at' => $x->created_at])->values()->all(),
            'created_at' => $a->created_at, 'updated_at' => $a->updated_at,
        ];
    }

    // --- weeks ----------------------------------------------------------------

    public function weeks(Request $request)
    {
        $this->ensureCurrentWeek($request);
        $weeks = DB::table('kpi_weeks')->where('tenant_id', $this->tenant($request))->where('user_id', $this->user($request)->id)
            ->orderByDesc('week_start')->limit(26)->get();
        return $this->ok($request, $weeks->map(fn ($week) => $this->weekData($request, $week))->values()->all());
    }

    public function currentWeek(Request $request)
    {
        $id = $this->ensureCurrentWeek($request);
        $week = DB::table('kpi_weeks')->where('tenant_id', $this->tenant($request))->where('id', $id)->first();
        return $this->ok($request, $this->weekData($request, $week, true));
    }

    public function showWeek(Request $request, string $id)
    {
        $week = DB::table('kpi_weeks')->where('tenant_id', $this->tenant($request))->where('user_id', $this->user($request)->id)->where('id', $id)->first();
        if (!$week) return $this->fail($request, 'NOT_FOUND', 'kpi week not found', 404);
        return $this->ok($request, $this->weekData($request, $week, true));
    }

    // --- activities -----------------------------------------------------------

    public function createActivity(Request $request, string $weekId)
    {
        $key = $this->key($request);
        if (!$key) return $this->fail($request, 'VALIDATION_ERROR', 'A valid Idempotency-Key is required', 400, 'Idempotency-Key');
        $path = 'kpi/weeks/'.$weekId.'/activities';
        if ($replay = $this->replay($request, $key, $path)) return $replay;

        $tenant = $this->tenant($request);
        $week = DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('user_id', $this->user($request)->id)->where('id', $weekId)->first();
        if (!$week) return $this->fail($request, 'NOT_FOUND', 'kpi week not found', 404);
        if ((string) $week->week_start !== $this->currentMonday()) return $this->fail($request, 'CONFLICT', 'week is locked and cannot be edited', 409);

        $data = $request->validate([
            'name' => 'nullable|string|max:200',
            'status' => 'nullable|in:'.implode(',', self::STATUSES),
            'note' => 'nullable|string|max:2000',
        ]);
        $id = (string) Str::uuid();
        $position = (int) (DB::table('kpi_activities')->where('tenant_id', $tenant)->where('week_id', $weekId)->max('position') ?? -1) + 1;
        $result = DB::transaction(function () use ($request, $tenant, $weekId, $id, $data, $position) {
            DB::table('kpi_activities')->insert([
                'id' => $id, 'tenant_id' => $tenant, 'week_id' => $weekId, 'user_id' => $this->user($request)->id,
                'name' => trim((string) ($data['name'] ?? '')), 'status' => $data['status'] ?? 'not_started',
                'note' => trim((string) ($data['note'] ?? '')), 'position' => $position,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $item = $this->activityDetail($request, $id);
            $this->audit($request, 'create', $id, $item);
            return $item;
        });
        $this->remember($request, $key, $path, $result, 201);
        return $this->ok($request, $result, 201);
    }

    public function updateActivity(Request $request, string $id)
    {
        $context = $this->activityContext($request, $id);
        if (!$context) return $this->fail($request, 'NOT_FOUND', 'kpi activity not found', 404);
        if ($this->locked($context)) return $this->fail($request, 'CONFLICT', 'week is locked and cannot be edited', 409);

        $data = $request->validate([
            'name' => 'sometimes|nullable|string|max:200',
            'status' => 'sometimes|in:'.implode(',', self::STATUSES),
            'note' => 'sometimes|nullable|string|max:2000',
        ]);
        if (!$data) return $this->ok($request, $this->activityDetail($request, $id));

        $tenant = $this->tenant($request);
        $before = $this->activityDetail($request, $id);
        $updates = ['updated_at' => now()];
        if (array_key_exists('name', $data)) $updates['name'] = trim((string) ($data['name'] ?? ''));
        if (array_key_exists('status', $data)) $updates['status'] = $data['status'];
        if (array_key_exists('note', $data)) $updates['note'] = trim((string) ($data['note'] ?? ''));

        $result = DB::transaction(function () use ($request, $tenant, $id, $updates, $before) {
            DB::table('kpi_activities')->where('tenant_id', $tenant)->where('id', $id)->update($updates);
            $after = $this->activityDetail($request, $id);
            $this->audit($request, 'update', $id, $after, $before);
            return $after;
        });
        return $this->ok($request, $result);
    }

    public function deleteActivity(Request $request, string $id)
    {
        $context = $this->activityContext($request, $id);
        if (!$context) return $this->fail($request, 'NOT_FOUND', 'kpi activity not found', 404);
        if ($this->locked($context)) return $this->fail($request, 'CONFLICT', 'week is locked and cannot be edited', 409);

        $tenant = $this->tenant($request);
        $before = $this->activityDetail($request, $id);
        DB::transaction(function () use ($request, $tenant, $id, $before) {
            DB::table('kpi_activities')->where('tenant_id', $tenant)->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
            $this->audit($request, 'delete', $id, null, $before);
        });
        return $this->ok($request, ['id' => $id, 'deleted' => true]);
    }

    public function activityHistory(Request $request, string $id)
    {
        $context = $this->activityContext($request, $id);
        if (!$context) return $this->fail($request, 'NOT_FOUND', 'kpi activity not found', 404);
        return $this->ok($request, $this->historyPayload($request, $id));
    }

    private function historyPayload(Request $request, string $activityId): array
    {
        $events = DB::table('audit_events as e')
            ->leftJoin('users as u', function ($join) {
                $join->on('u.id', '=', 'e.actor_id')->on('u.tenant_id', '=', 'e.tenant_id');
            })
            ->where('e.tenant_id', $this->tenant($request))->where('e.entity_type', 'kpi_activity')->where('e.entity_id', $activityId)
            ->orderByDesc('e.created_at')->limit(100)
            ->get(['e.id', 'e.action', 'e.before_json', 'e.after_json', 'e.actor_id', 'e.created_at', 'u.name as actor_name']);
        return $events->map(fn ($e) => [
            'id' => $e->id, 'action' => $e->action, 'actor_id' => $e->actor_id, 'actor_name' => $e->actor_name,
            'before' => $e->before_json ? json_decode($e->before_json, true) : null,
            'after' => $e->after_json ? json_decode($e->after_json, true) : null,
            'created_at' => $e->created_at,
        ])->values()->all();
    }

    // --- checklist ------------------------------------------------------------

    public function addChecklist(Request $request, string $activityId)
    {
        $key = $this->key($request);
        if (!$key) return $this->fail($request, 'VALIDATION_ERROR', 'A valid Idempotency-Key is required', 400, 'Idempotency-Key');
        $path = 'kpi/activities/'.$activityId.'/checklist';
        if ($replay = $this->replay($request, $key, $path)) return $replay;

        $context = $this->activityContext($request, $activityId);
        if (!$context) return $this->fail($request, 'NOT_FOUND', 'kpi activity not found', 404);
        if ($this->locked($context)) return $this->fail($request, 'CONFLICT', 'week is locked and cannot be edited', 409);

        $data = $request->validate(['text' => 'required|string|max:500']);
        $tenant = $this->tenant($request);
        $id = (string) Str::uuid();
        $position = (int) (DB::table('kpi_checklist_items')->where('tenant_id', $tenant)->where('activity_id', $activityId)->max('position') ?? -1) + 1;
        $result = DB::transaction(function () use ($request, $tenant, $activityId, $id, $data, $position) {
            DB::table('kpi_checklist_items')->insert([
                'id' => $id, 'tenant_id' => $tenant, 'activity_id' => $activityId,
                'text' => trim($data['text']), 'is_done' => false, 'position' => $position,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('kpi_activities')->where('tenant_id', $tenant)->where('id', $activityId)->update(['updated_at' => now()]);
            $this->audit($request, 'checklist_add', $activityId, ['checklist_item_id' => $id, 'text' => trim($data['text'])]);
            return $this->activityDetail($request, $activityId);
        });
        $this->remember($request, $key, $path, $result, 201);
        return $this->ok($request, $result, 201);
    }

    public function updateChecklist(Request $request, string $id)
    {
        $context = $this->checklistContext($request, $id);
        if (!$context) return $this->fail($request, 'NOT_FOUND', 'checklist item not found', 404);
        if ($this->locked($context)) return $this->fail($request, 'CONFLICT', 'week is locked and cannot be edited', 409);

        $data = $request->validate([
            'is_done' => 'sometimes|boolean',
            'text' => 'sometimes|required|string|max:500',
        ]);
        if (!$data) return $this->ok($request, $this->activityDetail($request, $context->activity_id));

        $tenant = $this->tenant($request);
        $updates = ['updated_at' => now()];
        if (array_key_exists('is_done', $data)) $updates['is_done'] = (bool) $data['is_done'];
        if (array_key_exists('text', $data)) $updates['text'] = trim($data['text']);

        $result = DB::transaction(function () use ($request, $tenant, $id, $context, $updates, $data) {
            DB::table('kpi_checklist_items')->where('tenant_id', $tenant)->where('id', $id)->update($updates);
            DB::table('kpi_activities')->where('tenant_id', $tenant)->where('id', $context->activity_id)->update(['updated_at' => now()]);
            $after = ['checklist_item_id' => $id];
            if (array_key_exists('is_done', $data)) $after['is_done'] = (bool) $data['is_done'];
            if (array_key_exists('text', $data)) $after['text'] = trim($data['text']);
            $this->audit($request, 'checklist_update', $context->activity_id, $after, ['checklist_item_id' => $id, 'text' => $context->text, 'is_done' => (bool) $context->is_done]);
            return $this->activityDetail($request, $context->activity_id);
        });
        return $this->ok($request, $result);
    }

    public function deleteChecklist(Request $request, string $id)
    {
        $context = $this->checklistContext($request, $id);
        if (!$context) return $this->fail($request, 'NOT_FOUND', 'checklist item not found', 404);
        if ($this->locked($context)) return $this->fail($request, 'CONFLICT', 'week is locked and cannot be edited', 409);

        $tenant = $this->tenant($request);
        $result = DB::transaction(function () use ($request, $tenant, $id, $context) {
            DB::table('kpi_checklist_items')->where('tenant_id', $tenant)->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
            DB::table('kpi_activities')->where('tenant_id', $tenant)->where('id', $context->activity_id)->update(['updated_at' => now()]);
            $this->audit($request, 'checklist_remove', $context->activity_id, null, ['checklist_item_id' => $id, 'text' => $context->text]);
            return $this->activityDetail($request, $context->activity_id);
        });
        return $this->ok($request, $result);
    }

    // --- attachments ----------------------------------------------------------

    public function uploadAttachment(Request $request, string $activityId)
    {
        $key = $this->key($request);
        if (!$key) return $this->fail($request, 'VALIDATION_ERROR', 'A valid Idempotency-Key is required', 400, 'Idempotency-Key');
        $path = 'kpi/activities/'.$activityId.'/attachments';
        if ($replay = $this->replay($request, $key, $path)) return $replay;

        $context = $this->activityContext($request, $activityId);
        if (!$context) return $this->fail($request, 'NOT_FOUND', 'kpi activity not found', 404);
        if ($this->locked($context)) return $this->fail($request, 'CONFLICT', 'week is locked and cannot be edited', 409);

        $request->validate(['file' => 'required|file|max:10240']);
        $file = $request->file('file');
        $realPath = $file->getRealPath();
        $head = file_get_contents($realPath, false, null, 0, 16);
        $mime = str_starts_with($head, '%PDF-') ? 'application/pdf'
            : (str_starts_with($head, "\xFF\xD8\xFF") ? 'image/jpeg'
            : (str_starts_with($head, "\x89PNG\x0D\x0A\x1A\x0A") ? 'image/png'
            : (strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP' ? 'image/webp'
            : null)));
        if (!$mime) return $this->fail($request, 'VALIDATION_ERROR', 'File content must be PDF, JPEG, PNG, or WebP', 422, 'file');

        $tenant = $this->tenant($request);
        $filename = mb_substr(basename(str_replace('\\', '/', $file->getClientOriginalName())), 0, 255);
        $id = (string) Str::uuid();
        $result = DB::transaction(function () use ($request, $tenant, $activityId, $id, $filename, $mime, $file, $realPath) {
            $now = now();
            DB::statement(
                "INSERT INTO kpi_attachments (id,tenant_id,activity_id,filename,content_type,size_bytes,content,uploaded_by,created_at,updated_at) VALUES (?,?,?,?,?,?,decode(?, 'base64'),?,?,?)",
                [$id, $tenant, $activityId, $filename, $mime, $file->getSize(), base64_encode(file_get_contents($realPath)), $this->user($request)->id, $now, $now]
            );
            DB::table('kpi_activities')->where('tenant_id', $tenant)->where('id', $activityId)->update(['updated_at' => $now]);
            $this->audit($request, 'attachment_add', $activityId, ['attachment_id' => $id, 'filename' => $filename, 'content_type' => $mime, 'size_bytes' => $file->getSize()]);
            return $this->activityDetail($request, $activityId);
        });
        $this->remember($request, $key, $path, $result, 201);
        return $this->ok($request, $result, 201);
    }

    public function downloadAttachment(Request $request, string $id)
    {
        $attachment = $this->attachmentContext($request, $id);
        if (!$attachment) return $this->fail($request, 'NOT_FOUND', 'attachment not found', 404);
        $content = is_resource($attachment->content) ? stream_get_contents($attachment->content) : $attachment->content;
        return response($content, 200, [
            'Content-Type' => $attachment->content_type,
            'Content-Disposition' => 'inline; filename="'.str_replace('"', '', $attachment->filename).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function deleteAttachment(Request $request, string $id)
    {
        $attachment = $this->attachmentContext($request, $id);
        if (!$attachment) return $this->fail($request, 'NOT_FOUND', 'attachment not found', 404);
        if ($this->locked($attachment)) return $this->fail($request, 'CONFLICT', 'week is locked and cannot be edited', 409);

        $tenant = $this->tenant($request);
        $result = DB::transaction(function () use ($request, $tenant, $id, $attachment) {
            DB::table('kpi_attachments')->where('tenant_id', $tenant)->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => now(), 'updated_at' => now()]);
            DB::table('kpi_activities')->where('tenant_id', $tenant)->where('id', $attachment->activity_id)->update(['updated_at' => now()]);
            $this->audit($request, 'attachment_remove', $attachment->activity_id, null, ['attachment_id' => $id, 'filename' => $attachment->filename]);
            return $this->activityDetail($request, $attachment->activity_id);
        });
        return $this->ok($request, $result);
    }

    // --- KPI Tim (supervisor/manager/admin melihat staff yang diawasi) --------

    /**
     * Daftar id staff yang diawasi aktor:
     *  - admin/manager: semua user di tenant (selain diri sendiri).
     *  - supervisor: user di tim-nya sendiri + tim di divisi yang ia pimpin.
     *  - staff: tidak ada.
     */
    private function supervisedUserIds(Request $request): array
    {
        $actor = $this->user($request);
        $tenant = $this->tenant($request);
        if (in_array($actor->role, ['admin', 'manager'], true)) {
            return DB::table('users')->where('tenant_id', $tenant)->where('id', '!=', $actor->id)->pluck('id')->all();
        }
        // supervisor (or any non-admin/manager role granted kpi.team.view): own team +
        // teams in divisions this user leads.
        $teamIds = [];
        if (!empty($actor->team_id)) $teamIds[] = $actor->team_id;
        $ledDivisions = DB::table('division_leads')->where('tenant_id', $tenant)->where('user_id', $actor->id)->pluck('division_id')->all();
        if ($ledDivisions) {
            $teamIds = array_merge($teamIds, DB::table('teams')->where('tenant_id', $tenant)->whereIn('division_id', $ledDivisions)->pluck('id')->all());
        }
        $teamIds = array_values(array_unique(array_filter($teamIds)));
        if (!$teamIds) return [];
        return DB::table('users')->where('tenant_id', $tenant)->whereIn('team_id', $teamIds)->where('id', '!=', $actor->id)->pluck('id')->all();
    }

    private function canSupervise(Request $request, string $targetUserId): bool
    {
        if ($targetUserId === $this->user($request)->id) return false;
        if (!Permissions::can($this->tenant($request), $this->user($request)->role, 'kpi.team.detail')) return false;
        return in_array($targetUserId, $this->supervisedUserIds($request), true);
    }

    private function summarizeWeeks(string $tenant, $weeks): array
    {
        $weekIds = collect($weeks)->pluck('id')->all();
        if (!$weekIds) return [];
        $activities = DB::table('kpi_activities')->where('tenant_id', $tenant)->whereIn('week_id', $weekIds)->whereNull('deleted_at')->get(['id', 'week_id', 'status']);
        $actIds = $activities->pluck('id')->all();
        $checklist = [];
        if ($actIds) {
            foreach (DB::table('kpi_checklist_items')
                ->select('activity_id', DB::raw('count(*) as total'), DB::raw('count(*) filter (where is_done) as done'))
                ->where('tenant_id', $tenant)->whereIn('activity_id', $actIds)->whereNull('deleted_at')
                ->groupBy('activity_id')->get() as $row) {
                $checklist[$row->activity_id] = ['total' => (int) $row->total, 'done' => (int) $row->done];
            }
        }
        $result = [];
        foreach ($weekIds as $wid) {
            $acts = $activities->where('week_id', $wid);
            $total = 0; $done = 0;
            foreach ($acts as $a) { $c = $checklist[$a->id] ?? null; if ($c) { $total += $c['total']; $done += $c['done']; } }
            $doneActivities = $acts->where('status', 'done')->count();
            if ($total > 0) $completion = (int) round($done / $total * 100);
            else $completion = $acts->count() ? (int) round($doneActivities / $acts->count() * 100) : 0;
            $result[$wid] = ['activity_count' => $acts->count(), 'done_count' => $doneActivities, 'completion' => $completion];
        }
        return $result;
    }

    public function team(Request $request)
    {
        $actor = $this->user($request);
        if (!Permissions::can($this->tenant($request), $actor->role, 'kpi.team.view')) {
            return $this->fail($request, 'FORBIDDEN', 'team view is not permitted for your role', 403);
        }
        $data = $request->validate(['week_start' => 'nullable|date_format:Y-m-d']);
        $weekStart = $data['week_start'] ?? $this->currentMonday();
        $tenant = $this->tenant($request);
        $ids = array_slice($this->supervisedUserIds($request), 0, 500);
        if (!$ids) return $this->ok($request, ['week_start' => $weekStart, 'members' => []]);

        $users = DB::table('users as u')
            ->leftJoin('teams as t', function ($join) { $join->on('t.id', '=', 'u.team_id')->on('t.tenant_id', '=', 'u.tenant_id'); })
            ->where('u.tenant_id', $tenant)->whereIn('u.id', $ids)->orderBy('u.name')
            ->get(['u.id', 'u.name', 'u.role', 'u.team_id', 't.name as team']);
        $weeks = DB::table('kpi_weeks')->where('tenant_id', $tenant)->whereIn('user_id', $ids)->where('week_start', $weekStart)->get();
        $weekByUser = [];
        foreach ($weeks as $w) $weekByUser[$w->user_id] = $w;
        $summary = $this->summarizeWeeks($tenant, $weeks);

        $members = $users->map(function ($u) use ($weekByUser, $summary) {
            $w = $weekByUser[$u->id] ?? null;
            $s = $w ? ($summary[$w->id] ?? null) : null;
            return [
                'user' => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role, 'team' => $u->team],
                'week_id' => $w->id ?? null,
                'has_week' => $w !== null,
                'activity_count' => $s['activity_count'] ?? 0,
                'done_count' => $s['done_count'] ?? 0,
                'completion' => $s['completion'] ?? 0,
            ];
        })->values()->all();
        return $this->ok($request, ['week_start' => $weekStart, 'members' => $members]);
    }

    public function userWeeks(Request $request, string $userId)
    {
        if (!$this->canSupervise($request, $userId)) return $this->fail($request, 'NOT_FOUND', 'staff not found', 404);
        $weeks = DB::table('kpi_weeks')->where('tenant_id', $this->tenant($request))->where('user_id', $userId)
            ->orderByDesc('week_start')->limit(26)->get();
        return $this->ok($request, $weeks->map(fn ($week) => $this->weekData($request, $week))->values()->all());
    }

    public function userWeek(Request $request, string $userId, string $weekId)
    {
        if (!$this->canSupervise($request, $userId)) return $this->fail($request, 'NOT_FOUND', 'staff not found', 404);
        $week = DB::table('kpi_weeks')->where('tenant_id', $this->tenant($request))->where('user_id', $userId)->where('id', $weekId)->first();
        if (!$week) return $this->fail($request, 'NOT_FOUND', 'kpi week not found', 404);
        return $this->ok($request, $this->weekData($request, $week, true));
    }

    public function userActivityHistory(Request $request, string $userId, string $activityId)
    {
        if (!$this->canSupervise($request, $userId)) return $this->fail($request, 'NOT_FOUND', 'staff not found', 404);
        $owns = DB::table('kpi_activities')->where('tenant_id', $this->tenant($request))->where('user_id', $userId)->where('id', $activityId)->exists();
        if (!$owns) return $this->fail($request, 'NOT_FOUND', 'kpi activity not found', 404);
        return $this->ok($request, $this->historyPayload($request, $activityId));
    }

    private function canManageTeam(Request $request, string $userId): bool
    {
        return $this->canSupervise($request, $userId)
            && Permissions::can($this->tenant($request), $this->user($request)->role, 'kpi.team.manage');
    }

    public function setGoals(Request $request, string $userId, string $weekId)
    {
        if (!$this->canManageTeam($request, $userId)) return $this->fail($request, 'NOT_FOUND', 'staff not found', 404);
        $tenant = $this->tenant($request);
        $week = DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('user_id', $userId)->where('id', $weekId)->first();
        if (!$week) return $this->fail($request, 'NOT_FOUND', 'kpi week not found', 404);
        $d = $request->validate(['goals' => 'present|array|max:20', 'goals.*' => 'string|max:200']);
        $goals = array_values(array_filter(array_map(fn ($g) => trim((string) $g), $d['goals']), fn ($g) => $g !== ''));
        $before = is_string($week->goals) ? (json_decode($week->goals, true) ?: []) : (($week->goals ?? []) ?: []);
        DB::transaction(function () use ($request, $tenant, $weekId, $userId, $goals, $before) {
            DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('id', $weekId)->update(['goals' => json_encode($goals), 'updated_at' => now()]);
            DB::table('audit_events')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'actor_id' => $this->user($request)->id, 'actor_source' => 'user', 'action' => 'kpi_goals_set', 'entity_type' => 'kpi_week', 'entity_id' => $weekId, 'before_json' => json_encode(['goals' => $before]), 'after_json' => json_encode(['goals' => $goals, 'user_id' => $userId]), 'request_id' => $request->attributes->get('request_id'), 'created_at' => now()]);
        });
        $week = DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('id', $weekId)->first();
        return $this->ok($request, $this->weekData($request, $week, true));
    }

    public function setReview(Request $request, string $userId, string $weekId)
    {
        if (!$this->canManageTeam($request, $userId)) return $this->fail($request, 'NOT_FOUND', 'staff not found', 404);
        $tenant = $this->tenant($request);
        $week = DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('user_id', $userId)->where('id', $weekId)->first();
        if (!$week) return $this->fail($request, 'NOT_FOUND', 'kpi week not found', 404);
        $d = $request->validate(['rating' => 'required|integer|between:1,5', 'comment' => 'nullable|string|max:2000']);
        DB::transaction(function () use ($request, $tenant, $weekId, $userId, $d, $week) {
            DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('id', $weekId)->update([
                'review_by' => $this->user($request)->id, 'review_rating' => $d['rating'],
                'review_comment' => $d['comment'] ?? null, 'reviewed_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('audit_events')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'actor_id' => $this->user($request)->id, 'actor_source' => 'user', 'action' => 'kpi_review', 'entity_type' => 'kpi_week', 'entity_id' => $weekId, 'before_json' => json_encode(['rating' => $week->review_rating]), 'after_json' => json_encode(['rating' => $d['rating'], 'user_id' => $userId]), 'request_id' => $request->attributes->get('request_id'), 'created_at' => now()]);
        });
        $week = DB::table('kpi_weeks')->where('tenant_id', $tenant)->where('id', $weekId)->first();
        return $this->ok($request, $this->weekData($request, $week, true));
    }

    // --- Task templates (recurring weekly tasks) ------------------------------

    private function canManageTemplates(Request $request): bool
    {
        return Permissions::can($this->tenant($request), $this->user($request)->role, 'kpi.task_template.manage');
    }

    private function targetableTeamIds(Request $request): array
    {
        $actor = $this->user($request);
        $tenant = $this->tenant($request);
        if (in_array($actor->role, ['admin', 'manager'], true)) {
            return DB::table('teams')->where('tenant_id', $tenant)->pluck('id')->all();
        }
        $teamIds = [];
        if (!empty($actor->team_id)) $teamIds[] = $actor->team_id;
        $led = DB::table('division_leads')->where('tenant_id', $tenant)->where('user_id', $actor->id)->pluck('division_id')->all();
        if ($led) $teamIds = array_merge($teamIds, DB::table('teams')->where('tenant_id', $tenant)->whereIn('division_id', $led)->pluck('id')->all());
        return array_values(array_unique(array_filter($teamIds)));
    }

    private function targetableUserIds(Request $request): array
    {
        $actor = $this->user($request);
        if (in_array($actor->role, ['admin', 'manager'], true)) {
            return DB::table('users')->where('tenant_id', $this->tenant($request))->pluck('id')->all();
        }
        return $this->supervisedUserIds($request);
    }

    private function canManageTemplate(Request $request, object $tpl): bool
    {
        $actor = $this->user($request);
        if (in_array($actor->role, ['admin', 'manager'], true)) return true;
        if ($tpl->created_by === $actor->id) return true;
        return $tpl->target_type === 'team' && in_array($tpl->team_id, $this->targetableTeamIds($request), true);
    }

    private function templateData(Request $request, object $tpl): array
    {
        $tenant = $this->tenant($request);
        $targets = $tpl->target_type === 'users'
            ? DB::table('kpi_task_template_targets as t')
                ->join('users as u', function ($j) { $j->on('u.id', '=', 't.user_id')->on('u.tenant_id', '=', 't.tenant_id'); })
                ->where('t.tenant_id', $tenant)->where('t.template_id', $tpl->id)
                ->get(['u.id', 'u.name'])->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()->all()
            : [];
        $teamName = $tpl->team_id ? DB::table('teams')->where('tenant_id', $tenant)->where('id', $tpl->team_id)->value('name') : null;
        return [
            'id' => $tpl->id, 'title' => $tpl->title, 'note' => $tpl->note,
            'default_checklist' => is_string($tpl->default_checklist) ? (json_decode($tpl->default_checklist, true) ?: []) : (($tpl->default_checklist ?? []) ?: []),
            'target_type' => $tpl->target_type, 'team_id' => $tpl->team_id, 'team_name' => $teamName,
            'targets' => $targets, 'is_active' => (bool) $tpl->is_active,
            'created_at' => $tpl->created_at, 'updated_at' => $tpl->updated_at,
        ];
    }

    public function taskTemplates(Request $request)
    {
        if (!$this->canManageTemplates($request)) return $this->fail($request, 'FORBIDDEN', 'tidak diizinkan mengelola template', 403);
        $tenant = $this->tenant($request);
        $actor = $this->user($request);
        $q = DB::table('kpi_task_templates')->where('tenant_id', $tenant)->whereNull('deleted_at');
        if (!in_array($actor->role, ['admin', 'manager'], true)) {
            $teamIds = $this->targetableTeamIds($request);
            $q->where(function ($w) use ($actor, $teamIds) {
                $w->where('created_by', $actor->id);
                if ($teamIds) $w->orWhere(function ($t) use ($teamIds) { $t->where('target_type', 'team')->whereIn('team_id', $teamIds); });
            });
        }
        $rows = $q->orderByDesc('updated_at')->limit(100)->get();
        return $this->ok($request, $rows->map(fn ($tpl) => $this->templateData($request, $tpl))->values()->all());
    }

    public function createTaskTemplate(Request $request)
    {
        $key = $this->key($request);
        if (!$key) return $this->fail($request, 'VALIDATION_ERROR', 'A valid Idempotency-Key is required', 400, 'Idempotency-Key');
        $path = 'kpi/task-templates';
        if ($replay = $this->replay($request, $key, $path)) return $replay;
        if (!$this->canManageTemplates($request)) return $this->fail($request, 'FORBIDDEN', 'tidak diizinkan mengelola template', 403);

        $d = $request->validate([
            'title' => 'required|string|max:200',
            'note' => 'nullable|string|max:2000',
            'default_checklist' => 'array|max:50',
            'default_checklist.*' => 'string|max:200',
            'target_type' => 'required|in:team,users',
            'team_id' => 'required_if:target_type,team|uuid',
            'user_ids' => 'required_if:target_type,users|array|min:1|max:200',
            'user_ids.*' => 'uuid',
        ]);
        $tenant = $this->tenant($request);
        $targetUserIds = [];
        if ($d['target_type'] === 'team') {
            if (!in_array($d['team_id'], $this->targetableTeamIds($request), true)) {
                return $this->fail($request, 'VALIDATION_ERROR', 'tim di luar lingkup Anda', 422, 'team_id');
            }
            $targetUserIds = DB::table('users')->where('tenant_id', $tenant)->where('team_id', $d['team_id'])->pluck('id')->all();
        } else {
            $ids = array_values(array_unique($d['user_ids']));
            $scope = $this->targetableUserIds($request);
            if (array_diff($ids, $scope)) return $this->fail($request, 'VALIDATION_ERROR', 'ada user di luar lingkup Anda', 422, 'user_ids');
            $targetUserIds = $ids;
        }

        $checklist = array_values(array_filter(array_map(fn ($x) => trim((string) $x), $d['default_checklist'] ?? []), fn ($x) => $x !== ''));
        $id = (string) Str::uuid();
        $result = DB::transaction(function () use ($request, $tenant, $id, $d, $checklist) {
            DB::table('kpi_task_templates')->insert([
                'id' => $id, 'tenant_id' => $tenant, 'created_by' => $this->user($request)->id,
                'title' => trim($d['title']), 'note' => trim((string) ($d['note'] ?? '')),
                'default_checklist' => json_encode($checklist), 'target_type' => $d['target_type'],
                'team_id' => $d['target_type'] === 'team' ? $d['team_id'] : null,
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($d['target_type'] === 'users') {
                foreach (array_values(array_unique($d['user_ids'])) as $uid) {
                    DB::table('kpi_task_template_targets')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'template_id' => $id, 'user_id' => $uid, 'created_at' => now()]);
                }
            }
            $item = $this->templateData($request, DB::table('kpi_task_templates')->where('tenant_id', $tenant)->where('id', $id)->first());
            $this->audit2($request, 'create', 'kpi_task_template', $id, $item);
            return $item;
        });
        // Backfill into targeted users' current week so it appears immediately.
        $this->backfillTemplate($request, $targetUserIds);
        $this->remember($request, $key, $path, $result, 201);
        return $this->ok($request, $result, 201);
    }

    public function updateTaskTemplate(Request $request, string $id)
    {
        if (!$this->canManageTemplates($request)) return $this->fail($request, 'FORBIDDEN', 'tidak diizinkan mengelola template', 403);
        $tenant = $this->tenant($request);
        $tpl = DB::table('kpi_task_templates')->where('tenant_id', $tenant)->where('id', $id)->whereNull('deleted_at')->first();
        if (!$tpl) return $this->fail($request, 'NOT_FOUND', 'template not found', 404);
        if (!$this->canManageTemplate($request, $tpl)) return $this->fail($request, 'FORBIDDEN', 'template di luar lingkup Anda', 403);

        $d = $request->validate([
            'title' => 'sometimes|required|string|max:200',
            'note' => 'sometimes|nullable|string|max:2000',
            'default_checklist' => 'sometimes|array|max:50',
            'default_checklist.*' => 'string|max:200',
            'is_active' => 'sometimes|boolean',
        ]);
        if (!$d) return $this->ok($request, $this->templateData($request, $tpl));
        $updates = ['updated_at' => now()];
        if (array_key_exists('title', $d)) $updates['title'] = trim($d['title']);
        if (array_key_exists('note', $d)) $updates['note'] = trim((string) ($d['note'] ?? ''));
        if (array_key_exists('is_active', $d)) $updates['is_active'] = (bool) $d['is_active'];
        if (array_key_exists('default_checklist', $d)) {
            $updates['default_checklist'] = json_encode(array_values(array_filter(array_map(fn ($x) => trim((string) $x), $d['default_checklist']), fn ($x) => $x !== '')));
        }
        $before = $this->templateData($request, $tpl);
        $result = DB::transaction(function () use ($request, $tenant, $id, $updates, $before) {
            DB::table('kpi_task_templates')->where('tenant_id', $tenant)->where('id', $id)->update($updates);
            $after = $this->templateData($request, DB::table('kpi_task_templates')->where('tenant_id', $tenant)->where('id', $id)->first());
            $this->audit2($request, 'update', 'kpi_task_template', $id, $after, $before);
            return $after;
        });
        return $this->ok($request, $result);
    }

    public function deleteTaskTemplate(Request $request, string $id)
    {
        if (!$this->canManageTemplates($request)) return $this->fail($request, 'FORBIDDEN', 'tidak diizinkan mengelola template', 403);
        $tenant = $this->tenant($request);
        $tpl = DB::table('kpi_task_templates')->where('tenant_id', $tenant)->where('id', $id)->whereNull('deleted_at')->first();
        if (!$tpl) return $this->fail($request, 'NOT_FOUND', 'template not found', 404);
        if (!$this->canManageTemplate($request, $tpl)) return $this->fail($request, 'FORBIDDEN', 'template di luar lingkup Anda', 403);
        DB::transaction(function () use ($request, $tenant, $id, $tpl) {
            DB::table('kpi_task_templates')->where('tenant_id', $tenant)->where('id', $id)->update(['is_active' => false, 'deleted_at' => now(), 'updated_at' => now()]);
            $this->audit2($request, 'delete', 'kpi_task_template', $id, null, $this->templateData($request, $tpl));
        });
        return $this->ok($request, ['id' => $id, 'deleted' => true]);
    }

    private function backfillTemplate(Request $request, array $userIds): void
    {
        if (!$userIds) return;
        $tenant = $this->tenant($request);
        $monday = $this->currentMonday();
        $weeks = DB::table('kpi_weeks')->where('tenant_id', $tenant)->whereIn('user_id', $userIds)->where('week_start', $monday)->get(['id', 'user_id']);
        foreach ($weeks as $w) $this->materializeTemplates($request, $w->user_id, $w->id);
    }

    private function audit2(Request $request, string $action, string $entityType, string $entityId, ?array $after = null, ?array $before = null): void
    {
        DB::table('audit_events')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant($request), 'actor_id' => $this->user($request)->id,
            'actor_source' => 'user', 'action' => $action, 'entity_type' => $entityType, 'entity_id' => $entityId,
            'before_json' => $before !== null ? json_encode($before) : null,
            'after_json' => $after !== null ? json_encode($after) : null,
            'request_id' => $request->attributes->get('request_id'), 'created_at' => now(),
        ]);
    }
}
