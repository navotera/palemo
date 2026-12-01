<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Configurable role × permission matrix with grouping and dependencies.
 *
 * Resolution: admin is always allowed; otherwise a per-tenant override row in
 * `role_permissions` wins over the code default; a permission is only effective when
 * all of its `requires` are also effective. This keeps current behaviour as the
 * default while letting an admin re-assign capabilities per role without a deploy.
 *
 * Only clearly single-gate, tenant-level capabilities live here. Resource-scoped
 * checks (ownership, project membership, division leads, knowledge sharing) stay in
 * their controllers and may ADD access on top of this matrix.
 */
class Permissions
{
    /** Editable roles (admin is implicit-allow and never stored/toggled). */
    public const EDITABLE_ROLES = ['manager', 'supervisor', 'staff'];

    /** key => [label, description, group, defaults (roles, excl. admin), requires (keys)] */
    public const CATALOG = [
        'users.manage' => [
            'label' => 'Kelola user & role',
            'description' => 'Menambah user dan mengubah perannya.',
            'group' => 'Organisasi & User',
            'defaults' => ['manager'],
            'requires' => [],
        ],
        'org.manage' => [
            'label' => 'Kelola organisasi',
            'description' => 'Mengatur keanggotaan tim & divisi.',
            'group' => 'Organisasi & User',
            'defaults' => ['manager'],
            'requires' => [],
        ],
        'kpi.team.view' => [
            'label' => 'Lihat ringkasan KPI Tim',
            'description' => 'Melihat daftar & ringkasan pencapaian staff yang diawasi.',
            'group' => 'KPI Tim',
            'defaults' => ['manager', 'supervisor'],
            'requires' => [],
        ],
        'kpi.team.detail' => [
            'label' => 'Lihat detail KPI staff',
            'description' => 'Membuka detail minggu, aktivitas, dan audit trail staff (read-only).',
            'group' => 'KPI Tim',
            'defaults' => ['manager', 'supervisor'],
            'requires' => ['kpi.team.view'],
        ],
        'kpi.team.manage' => [
            'label' => 'Kelola target & review KPI staff',
            'description' => 'Menetapkan target (goals) dan memberi review/rating pada KPI staff.',
            'group' => 'KPI Tim',
            'defaults' => ['manager', 'supervisor'],
            'requires' => ['kpi.team.detail'],
        ],
        'kpi.task_template.manage' => [
            'label' => 'Kelola template task mingguan',
            'description' => 'Membuat task berulang yang otomatis muncul di KPI staff tiap minggu.',
            'group' => 'KPI Tim',
            'defaults' => ['manager', 'supervisor'],
            'requires' => [],
        ],
    ];

    public static function can(string $tenantId, string $role, string $key): bool
    {
        if ($role === 'admin') return true;
        if (!isset(self::CATALOG[$key])) return false;
        if (!self::rawAllowed($tenantId, $role, $key)) return false;
        foreach (self::CATALOG[$key]['requires'] ?? [] as $dep) {
            if (!self::can($tenantId, $role, $dep)) return false;
        }
        return true;
    }

    /** Stored/default value for one (role, key) ignoring dependencies. */
    private static function rawAllowed(string $tenantId, string $role, string $key): bool
    {
        $row = DB::table('role_permissions')
            ->where('tenant_id', $tenantId)->where('role', $role)->where('permission_key', $key)
            ->first();
        if ($row) return (bool) $row->allowed;
        return in_array($role, self::CATALOG[$key]['defaults'] ?? [], true);
    }

    /** Effective-raw matrix (stored/default per key) for the editable roles. */
    public static function matrix(string $tenantId): array
    {
        $overrides = [];
        foreach (DB::table('role_permissions')->where('tenant_id', $tenantId)->get() as $row) {
            $overrides[$row->role][$row->permission_key] = (bool) $row->allowed;
        }
        $result = [];
        foreach (self::EDITABLE_ROLES as $role) {
            foreach (self::CATALOG as $key => $meta) {
                $result[$role][$key] = $overrides[$role][$key] ?? in_array($role, $meta['defaults'], true);
            }
        }
        return $result;
    }

    /**
     * Resolve a toggle into the full set of (key => allowed) changes:
     * enabling a key also enables everything it requires; disabling a key also
     * disables everything that requires it (transitively).
     */
    public static function cascade(string $key, bool $allowed): array
    {
        $changes = [$key => $allowed];
        if ($allowed) {
            foreach (self::CATALOG[$key]['requires'] ?? [] as $dep) {
                $changes += self::cascade($dep, true);
            }
        } else {
            foreach (self::CATALOG as $k => $meta) {
                if (in_array($key, $meta['requires'] ?? [], true)) {
                    $changes += self::cascade($k, false);
                }
            }
        }
        return $changes;
    }
}
