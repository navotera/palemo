# Basic App Features & Roles — Reference Notes

> Catatan acuan reusable untuk **app ini (Palemo/NPMS)** dan app lain: cara menerapkan
> User & Roles, Impersonate, Cron/Scheduler, dan delegasi permission yang fleksibel.
> Didasarkan pada implementasi nyata di repo ini (bukan teori). Pola di sini sudah
> terbukti jalan dan bisa disalin ke app baru.
>
> Stack acuan: Laravel 10 (HTTP layer gaya query-builder) + PostgreSQL + React/TS (SPA,
> cookie session). Lihat `AGENTS.md` dan `specs/` untuk aturan wajib (tenant isolation,
> audit, idempotency).

---

## 1. User & Roles

### Model peran
- Peran disimpan sebagai **kolom `role` (text) di tabel `users`**, dibatasi dengan CHECK
  constraint SQL: **`('admin','manager','supervisor','staff')`** (migrasi
  `db/migrations/000001_phase_zero_foundation.up.sql`). Tidak ada paket RBAC (tidak ada
  Spatie), tidak ada enum class — cukup string + CHECK.
- Setiap user juga punya `tenant_id`, `team_id`, dan (opsional) relasi divisi. Identitas
  ini **selalu diturunkan dari principal yang terautentikasi**, tidak dari request body.

### Arti tiap peran (konvensi app ini)
| Role | Maksud | Contoh hak |
|---|---|---|
| `admin` | Pemilik workspace/tenant | Semua; satu-satunya yang boleh impersonate; kelola user & setting |
| `manager` | Manajemen lintas tim | Kelola template/divisi/tim, setting master data |
| `supervisor` | Pengawas staff di tim/divisinya | Menilai & memantau staff (mis. KPI) |
| `staff` | Pelaksana | Mengelola pekerjaan & KPI miliknya sendiri |

### Matriks Role × Kapabilitas (EFEKTIF — dibaca dari kode, bukan konfigurasi)

> Penting: app ini **belum punya matriks permission yang bisa dikonfigurasi**. Otorisasi
> **hardcoded di tiap endpoint** (cek role inline + kepemilikan + tabel keanggotaan). Tabel
> di bawah = ringkasan hak **efektif** yang berlaku sekarang, hasil membaca cek role di
> controller. Untuk membuatnya bisa diedit admin tanpa deploy, lihat §5 (tabel `role_permissions`).

Legenda: ✓ = boleh · — = tidak · ◧ = bersyarat (lihat catatan / delegasi data-driven).

| Kapabilitas | Admin | Manager | Supervisor | Staff |
|---|:--:|:--:|:--:|:--:|
| Kelola user & tetapkan role (`POST /settings/users`) | ✓ | ✓ | — | — |
| **Impersonate** user (target non-admin) | ✓ | — | — | — |
| Setting tenant: integrasi GitHub/AI, umum, notifikasi | ✓ | — | — | — |
| Buat divisi/tim | ✓ | ✓ | — | — |
| Ubah divisi/tim, set **division leads** | ✓ | — | — | — |
| Atur keanggotaan tim & divisi | ✓ | ✓ | — | — |
| Master data: project types, metadata fields, knowledge types | ✓ | ✓ | — | — |
| Edit **default** knowledge type | ✓ | — | — | — |
| Kelola project template | ✓ | ✓ | ◧ pemilik | — |
| Buat/kelola project | ✓ | ✓ | ◧ pembuat/member | ◧ pembuat/member |
| Review project / realization | ✓ | ✓ | ◧ reviewer/pembuat | ◧ reviewer/pembuat |
| KPI **milik sendiri** (lihat & kelola) | ✓ | ✓ | ✓ | ✓ |
| **KPI Tim** (lihat KPI staff yang diawasi) | ✓ se-tenant | ✓ se-tenant | ◧ tim sendiri + divisi yang dipimpin | — |
| Knowledge: buat/edit **milik sendiri** | ✓ | ✓ | ✓ | ✓ |
| Knowledge: edit milik orang lain | ✓ | ✓ | ◧ delegated editor | ◧ delegated editor |
| Knowledge: transfer kepemilikan | ✓ | — | ◧ pemilik | ◧ pemilik |

**Catatan delegasi data-driven (lintas role, menambah hak di atas):**
- **`division_leads`** — user (role apa pun) yang jadi lead sebuah divisi mendapat hak kelola
  dalam divisi itu (mis. supervisor jadi lead → KPI Tim mencakup tim di divisi tsb).
- **`project_people`** (`member`/`reviewer`) — akses & review pada project tertentu.
- **Keanggotaan tim/divisi** — menentukan cakupan "tim sendiri".
- **Sharing Knowledge** (`accessible_division_ids`/`team_ids`/`user_ids`) — akses per-record.

Sumber (contoh): `AuthController` (impersonate), `WorkspaceController::adminOnly()` + cek
`['admin','manager']`, `KpiController::supervisedUserIds()`, `ProjectTemplateController::canManage*`,
`PlatformController` (knowledge ownership/sharing).

### Cara menetapkan (UI)
- **Settings → "Users & Roles"** (`web/src/SettingsPage.tsx`): tambah user (nama, email,
  team, role), cari & filter per role, pagination.
- Backend: `POST /api/v1/settings/users` (`WorkspaceController::createUser`) — admin/manager
  only, `Idempotency-Key` wajib, menulis audit event. User baru di-assign ke tim + salah
  satu role terkontrol.

### Membaca peran/aktor di backend
```php
// Semua controller mengambil aktor dari atribut request yang di-set middleware ApiContext:
private function user(Request $r): object { return $r->attributes->get('principal'); }
private function tenant(Request $r): string { return $this->user($r)->tenant_id; }
// principal = baris stdClass dari tabel users (punya ->id, ->tenant_id, ->team_id, ->role)
```

---

## 2. Autentikasi & Middleware

- SPA dashboard memakai **cookie session terenkripsi `npms_session`** (bukan Bearer token).
  Isinya `Crypt::encryptString($user->id)`, httpOnly, SameSite=Lax.
- Grup route terlindungi: `Route::middleware(['npms-session','npms'])` di
  `backend/routes/api.php`.
  - `npms-session` (`NpmsSession`) — boot cookie encryption + session (agar impersonate jalan).
  - `npms` (`App\Http\Middleware\ApiContext`) — resolusi principal + tenant + request_id.
- `ApiContext` (`backend/app/Http/Middleware/ApiContext.php`):
  1. set `request_id` (uuid) untuk audit & response envelope.
  2. dekripsi cookie → `users` row; `401 UNAUTHORIZED` bila tidak ada.
  3. **jika sedang impersonate**, tukar principal ke user yang diimpersonasi (lihat §4).
  4. `request->attributes->set('principal', $user)`.
- Frontend: tiap komponen punya helper `api<T>(path,{credentials:"include"})` + TanStack
  Query; identitas user dari `GET /api/v1/auth/me`.

---

## 3. Cron / Scheduler & Queue

- **Laravel Scheduler** di `backend/app/Console/Kernel.php`:
  ```php
  $schedule->command('notifications:sync-events')->everyFifteenMinutes()->withoutOverlapping();
  $schedule->command('notifications:queue-email')->everyMinute()->withoutOverlapping();
  ```
  Command ada di `backend/app/Console/Commands/`.
- **Queue worker**: tabel job di `laravel_queue_jobs` (migrasi `000061`), diproses
  `php artisan queue:work`.
- **Dev**: `Start-Dev.ps1` sudah menjalankan API + frontend + **scheduler** + **queue**
  bersamaan (log: `.scheduler-dev.log`, `.queue-dev.log`).
- **Produksi**: daftarkan satu cron OS `* * * * * php artisan schedule:run` + proses
  `queue:work` yang disupervisi (systemd/Supervisor). Scheduler yang menentukan frekuensi
  tiap command, bukan cron OS.
- **Untuk app lain**: taruh pekerjaan periodik di `Console/Kernel::schedule()`
  (`->everyMinute()`, `->dailyAt()`, `->cron('...')`, selalu `->withoutOverlapping()` untuk
  job yang tidak boleh tumpang tindih), dan pekerjaan berat/retryable ke queue.

---

## 4. Impersonate

Tujuan: admin "masuk sebagai" user lain untuk melihat/menguji tampilan dari sudut pandang
user tersebut. **Sudah terpasang end-to-end** di app ini.

### Paket & model
- `lab404/laravel-impersonate`. `User` model (`backend/app/Models/User.php`) pakai trait
  `Impersonate`:
  ```php
  public function canImpersonate(): bool  { return $this->role === 'admin' && !$this->isImpersonated(); }
  public function canBeImpersonated(): bool{ return $this->role !== 'admin'; }
  ```

### Aturan (ditegakkan di backend — `AuthController`)
- **Hanya `admin`** yang boleh memulai impersonation; tidak boleh impersonate-di-dalam-impersonate.
- Target **harus satu tenant** dan **bukan admin** (jadi boleh manager/supervisor/staff).
- `Idempotency-Key` wajib di `POST`.
- Setiap mulai/berhenti ditulis ke `audit_events` (`impersonation_started` / `impersonation_stopped`).

### Endpoint
```
GET    /api/v1/auth/impersonation         -> status { active, impersonator_id, user }
POST   /api/v1/auth/impersonation/{id}    -> mulai (admin only, Idempotency-Key)
DELETE /api/v1/auth/impersonation         -> berhenti (kembali ke akun admin)
```

### Alur UI
- **Settings → Users & Roles**: tombol impersonate muncul di tiap user (hanya jika
  `currentUserRole === "admin"` dan target bukan admin) → konfirmasi → `POST` → reload.
- Saat aktif, `App.tsx` menampilkan **banner "You are viewing … as another user"** +
  tombol **"Return to my account"** (`DELETE`).

### Cara kerja teknis (kunci)
`ApiContext` menukar `principal` ke user yang diimpersonasi bila: cookie `npms_session` =
id impersonator, web-guard login aktif, dan kandidat impersonasi satu tenant. **Karena
semua controller membaca `principal`, impersonation otomatis berlaku ke SEMUA fitur** —
termasuk KPI — tanpa kode tambahan per-fitur.

### Implikasi penting untuk fitur ber-"milik sendiri" (mis. KPI Saya)
Endpoint yang men-scope ke `principal->id` (data milik sendiri) akan menampilkan data
**user yang diimpersonasi**. Jadi:
- Admin **impersonate seorang staff** → buka layar itu → melihat data **staff tersebut**. ✅
- Admin **impersonate seorang supervisor** → melihat data **milik supervisor itu sendiri**,
  BUKAN data staff yang ia awasi — kecuali fitur itu memang punya *team view* yang
  menampilkan data anggota tim (lihat §6).

---

## 5. Delegasi permission yang fleksibel (pola app ini)

App ini **tidak** memakai matriks RBAC global. Otorisasi = kombinasi berlapis, dicek di
backend pada setiap mutasi & sensitive read:

1. **Role check inline**
   ```php
   if (!in_array($this->user($r)->role, ['admin','manager'], true))
       return $this->fail($r,'FORBIDDEN','admin or manager role required',403);
   ```
2. **Kepemilikan resource** — mis. `created_by === actor->id`.
3. **Keanggotaan / peran pada resource** (delegasi fleksibel, data-driven):
   - `project_people` (peran `member`/`reviewer` per project).
   - `division_leads` (user yang jadi lead sebuah divisi → hak kelola divisi itu).
   - keanggotaan tim/divisi (independent membership).
4. **Sharing eksplisit** — Knowledge memakai array `accessible_division_ids`,
   `accessible_team_ids`, `accessible_user_ids` (kosong = akses se-organisasi). Ini contoh
   "delegasi aksesibilitas yang fleksibel per record".
5. **Tenant scope** — SELALU `where('tenant_id', $tenant)`; lintas tenant → 404 (jangan
   bocorkan keberadaan resource).

**Prinsip:** frontend hanya usability (sembunyikan tombol); keputusan akses nyata di
backend. Deny by default.

### Matriks permission yang bisa dikonfigurasi (SUDAH DIBANGUN di repo ini)

Lapisan data-driven agar admin bisa mengatur kapabilitas per role tanpa deploy:
- **Tabel `role_permissions(tenant_id, role, permission_key, allowed)`** (migrasi `000067`) —
  baris = **override** atas default kode; tak ada baris = pakai default. `role` dibatasi
  `manager/supervisor/staff` (admin tak disimpan).
- **Helper `App\Support\Permissions`** (`backend/app/Support/Permissions.php`):
  - `CATALOG` — katalog permission key + label + default per role.
  - `can($tenantId, $role, $key)` — **admin selalu true** (tak bisa terkunci); selain itu:
    override di tabel → default kode. Deny by default untuk key tak dikenal.
  - `matrix($tenantId)` — matriks efektif untuk role yang bisa diedit.
- **Endpoint (admin only)**: `GET /api/v1/settings/role-permissions` (katalog + matriks),
  `PUT /api/v1/settings/role-permissions` (`{role, permission_key, allowed}`, teraudit).
- **UI**: Settings → **"Roles & Permissions"** (admin) — grid kapabilitas × role dengan
  centang; kolom Admin selalu aktif (terkunci).
- **Key yang sudah terpasang** ke gate nyata: `users.manage` (buat user),
  `org.manage` (keanggotaan tim/divisi), `kpi.team.view` (KPI Tim). Default = perilaku lama,
  jadi tidak ada yang berubah sampai admin mengubahnya. Key lain bisa ditambah ke `CATALOG`
  lalu dipanggil `Permissions::can(...)` di gate terkait.
- Delegasi data-driven lain (kepemilikan, `project_people`, `division_leads`, sharing
  Knowledge) tetap berlaku dan **menambah** akses di atas matriks ini.
- Prinsip tetap: cek di backend + 404 lintas tenant; jangan menaruh keputusan di klien.

**Untuk app lain**: salin pola ini (tabel override + helper `can()` dengan default kode +
endpoint admin + UI grid). Mulai dengan sedikit key single-gate, perluas bertahap.

---

## 6. Penerapan untuk KPI (tujuan: supervisor melihat KPI staff yang diawasi)

Kondisi sekarang:
- Backend KPI (`backend/app/Http/Controllers/KpiController.php`) men-scope semuanya ke
  **principal (milik sendiri)**. Jadi **impersonation sudah otomatis berlaku**: admin
  impersonate seorang **staff** → buka **Weekly KPI** → melihat KPI staff itu (read-only
  bila minggu sudah lampau). Ini jalan **hari ini**, tanpa kode baru.
- Untuk "**sebagai supervisor, lihat SEMUA staff yang diawasi**" dibutuhkan **team view KPI**
  (roadmap `specs/kpi-prd.md` §3): endpoint yang (a) menentukan staff di bawah supervisor
  via tim/divisi, (b) mengembalikan ringkasan KPI mereka, dengan otorisasi
  supervisor/manager/admin. Ini fitur tambahan, belum dibangun.

Langkah berikutnya yang disarankan (saat siap):
1. `GET /api/v1/kpi/team?week_start=` — daftar staff yang diawasi + ringkasan KPI mingguannya;
   authz: `supervisor`/`manager`/`admin` atas tim/divisi tempat ia bertanggung jawab
   (pakai `division_leads` + team/division membership), tenant-scoped, bounded, audit read bila perlu.
2. `GET /api/v1/kpi/users/{id}/weeks` & `.../weeks/{id}` versi read-only untuk supervisor
   melihat detail KPI satu staff (cek relasi pengawasan sebelum mengizinkan).
3. Frontend: mode "KPI Tim" (tabel staff + pencapaian), dan — bila diinginkan — tetap bisa
   dikombinasikan dengan impersonate untuk "menjadi" staff tertentu.

Sampai team view ada, cara cepat meninjau KPI seorang staff = **impersonate staff tersebut**
dari Settings → Users & Roles.

## 7. Referensi: RBAC Akunta (`C:\laragon\www\akunta`)

Akunta (monorepo Laravel 11 + SvelteKit) memakai **RBAC kustom** (bukan spatie/Filament),
di modul `modules/rbac` (`akunta/rbac`) + resolver di app `apps/accounting`, UI di `apps/accounting-web`.
Pola kuncinya sebagai acuan bila ingin memperkaya Palemo:

**Model & data**
- `roles` (`tenant_id` null = preset global, non-null = custom per tenant), `permissions`
  (per `app_id`, dikelompokkan `category`), pivot `role_permissions`.
- **Penugasan = baris `user_app_assignments`** (tuple `User × Role × App × Entity`):
  time-bounded (`valid_from/until`), bisa dicabut (`revoked_at/by`), menyimpan `assigned_by` —
  bukan sekadar kolom/pivot. Entity `null` = seluruh tenant.
- **Matriks hybrid**: katalog + default role→permission di `config/accounting_permissions.php`
  (±50 permission, `group`, default per role, **dependencies** antar-permission, inspector limits);
  tiap **workspace/entity** bisa **override** matriks & bikin role kustom — disimpan **JSON di
  `entities.workspace_settings`** (`role_permission_overrides`, `accounting_workspace_roles`),
  editable tanpa migrasi.

**Backend**
- Resolver `AccountingPermissions` (`allows`, `canManage`, `roleCodes`, `snapshot(entity)`,
  `revision(entity)` sha256 untuk optimistic-concurrency).
- Gate: `accounting.permission` (aksi) + `permissions.manage` (admin).
- **Middleware table-driven `EnforceSpaPermissions`**: map `[Controller][method] => permissionCode`
  → `Gate::authorize`, tanpa boilerplate per-controller. Permission dotted `resource.action`.
- `PermissionRegistry` mendaftarkan permission tiap app idempoten saat boot.
- **Keamanan saat berubah**: `UserAccessRevoker::revokeSessionsAndTokens()` tiap perubahan
  role/permission; semua mutasi transaksional + `lockForUpdate` + audit (modul `audit`).
- **Role-rank ladder** menentukan siapa boleh mengelola/impersonate siapa; `admin` hanya boleh
  diberikan `super_admin`; tak bisa ubah role sendiri.

**UI (SvelteKit, di Settings)**
- **"User & Roles"**: tab Assigned/Available; tabel assigned punya **dropdown Role** per user
  (→ `PATCH /role-management/{assignmentId}`), tombol Impersonate, modal Assign untuk user baru.
- **"Permissions"**: daftar role (+ buat role baru) × **matriks checkbox** per `group`, auto-enable
  dependency, Simpan/Restore default, tab Anggota (bulk-assign), dan **revision** (409 bila basi).
- `/me` menyuntik `permissions[]`, `roles[]`, `can_manage_permissions`, `is_impersonating` per entity;
  store `permissions.svelte.ts` → `can()` + nav guard di frontend.

**Perbandingan dengan Palemo (setelah sesi ini)**

| Aspek | Akunta | Palemo (sekarang) |
|---|---|---|
| Model role | `roles` + preset/custom + `user_app_assignments` (tuple, time-bound, revocable) | kolom `users.role` (satu role) + delegasi (`division_leads`, `project_people`) |
| Matriks permission | config catalog + **override JSON per-entity** + role kustom | config `Permissions::CATALOG` + **override tabel `role_permissions` per-tenant** |
| UI ubah role | dropdown per user (assignment) | dropdown per user (kolom role) ✓ |
| UI matriks | grid per role + group + dependency + members + revision | grid kapabilitas × role (checkbox), lebih sederhana |
| Enforcement | Gate + middleware table-driven | `Permissions::can()` di gate per-endpoint (3 key) |
| Saat role berubah | revoke sesi/token | revoke sesi via `token_version` (cookie lama invalid → login ulang) ✓ |
| Impersonate | kustom + rank ladder | lab404, admin-only |

**Yang bisa diadopsi Palemo (opsional):** middleware table-driven enforcement; revoke sesi saat
role berubah; permission dependencies + grouping di matriks; dan (jika butuh multi-entity) model
penugasan berbasis baris seperti `user_app_assignments`.

**File acuan (semua di `C:\laragon\www\akunta\`):**
- RBAC: `modules/rbac/{config/rbac.php, src/Models/*, src/Services/{AssignmentService,PermissionRegistry}.php, database/migrations/*}`
- Accounting backend: `apps/accounting/app/Services/{AccountingPermissions,UserAccessRevoker}.php`,
  `app/Http/Controllers/Api/Spa/{RoleManagementController,PermissionManagementController}.php`,
  `app/Http/Middleware/EnforceSpaPermissions.php`, `config/accounting_permissions.php`,
  `database/seeders/PresetRolesSeeder.php`
- UI (Svelte): `apps/accounting-web/src/routes/settings/+page.svelte` (User & Roles),
  `src/lib/components/settings/RoleManagement.svelte` (matriks), `src/lib/api/{role-management,permissions}.ts`,
  `src/lib/stores/permissions.svelte.ts`
