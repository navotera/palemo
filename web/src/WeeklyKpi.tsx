import { useEffect, useRef, useState } from "react";
import {
  useMutation,
  useQuery,
  useQueryClient,
} from "@tanstack/react-query";
import "./weekly-kpi.css";

/**
 * Weekly KPI — mode "KPI Saya" (inti, tersambung ke backend).
 *
 *  - Minggu berjalan (status "active")  -> bisa diedit, tersimpan ke API.
 *  - Minggu lampau (status "locked")    -> read-only (backend menolak edit 409).
 *  - Klik nama aktivitas yang sudah ada -> buka kartu detail (checklist, lampiran,
 *    audit trail). Baris tanpa nama -> inline editor.
 *
 * Target (goals) dari supervisor, review/rating, dan minta-izin-edit belum
 * memiliki backend (menyusul) — ditampilkan read-only/informasional.
 */

type ActivityStatus = "not_started" | "in_progress" | "done" | "blocked" | "postponed";

type ChecklistItem = {
  id: string;
  text: string;
  is_done: boolean;
  position: number;
};

type Attachment = {
  id: string;
  filename: string;
  content_type: string;
  size_bytes: number;
  uploaded_by: string | null;
  created_at: string;
};

type Activity = {
  id: string;
  week_id: string;
  name: string;
  status: ActivityStatus;
  note: string;
  position: number;
  checklist_total: number;
  checklist_done: number;
  attachment_count: number;
  checklist: ChecklistItem[];
  attachments: Attachment[];
  created_at: string;
  updated_at: string;
};

type ReviewData = {
  by: string | null;
  by_name: string | null;
  rating: number;
  comment: string;
  at: string | null;
};

type WeekSummary = {
  id: string;
  week_start: string;
  week_end: string;
  status: "active" | "locked";
  editable: boolean;
  goals: string[];
  activity_count: number;
  done_count: number;
  completion: number;
  review?: ReviewData | null;
};

type WeekDetail = WeekSummary & { activities: Activity[] };

type HistoryEntry = {
  id: string;
  action: string;
  actor_id: string | null;
  actor_name: string | null;
  before: Record<string, unknown> | null;
  after: Record<string, unknown> | null;
  created_at: string;
};

const STATUS_LABELS: Record<ActivityStatus, string> = {
  not_started: "Belum mulai",
  in_progress: "Berjalan",
  done: "Selesai",
  blocked: "Terblokir",
  postponed: "Ditunda",
};

const STATUS_ORDER: ActivityStatus[] = [
  "not_started",
  "in_progress",
  "done",
  "blocked",
  "postponed",
];

/* ---- API helper ---------------------------------------------------------- */

type Envelope<T> = { data: T; errors: null | Array<{ message: string }> };

async function api<T>(path: string, init?: RequestInit): Promise<T> {
  const response = await fetch(path, { credentials: "include", ...init });
  const body = (await response.json()) as Envelope<T>;
  if (!response.ok) throw new Error(body.errors?.[0]?.message ?? "Permintaan gagal");
  return body.data;
}

function jsonInit(method: string, body: unknown, idempotent = false): RequestInit {
  const headers: Record<string, string> = { "Content-Type": "application/json" };
  if (idempotent) headers["Idempotency-Key"] = crypto.randomUUID();
  return { method, headers, body: JSON.stringify(body) };
}

const attachmentUrl = (id: string) => `/api/v1/kpi/attachments/${id}`;

async function uploadAttachment(activityID: string, file: File): Promise<Activity> {
  const form = new FormData();
  form.append("file", file);
  const response = await fetch(`/api/v1/kpi/activities/${activityID}/attachments`, {
    method: "POST",
    credentials: "include",
    headers: { "Idempotency-Key": crypto.randomUUID() },
    body: form,
  });
  const body = (await response.json()) as Envelope<Activity>;
  if (!response.ok) throw new Error(body.errors?.[0]?.message ?? "Unggah gagal");
  return body.data;
}

/* ---- date helpers (week_start/week_end = YYYY-MM-DD) --------------------- */

function startOfWeek(date: Date): Date {
  const copy = new Date(date);
  const day = copy.getDay();
  const diff = (day + 6) % 7;
  copy.setDate(copy.getDate() - diff);
  copy.setHours(0, 0, 0, 0);
  return copy;
}
function addDays(date: Date, days: number): Date {
  const copy = new Date(date);
  copy.setDate(copy.getDate() + days);
  return copy;
}
function toISODate(date: Date): string {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, "0");
  const d = String(date.getDate()).padStart(2, "0");
  return `${y}-${m}-${d}`;
}
function formatSize(bytes: number): string {
  if (bytes < 1024) return `${bytes} B`;
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(0)} KB`;
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

const ID_FMT = new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short" });
const ID_FMT_FULL = new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", year: "numeric" });
const ID_DATETIME = new Intl.DateTimeFormat("id-ID", { day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" });
const ID_MONTH = new Intl.DateTimeFormat("id-ID", { month: "long", year: "numeric" });
const MONTHS_SHORT = Array.from({ length: 12 }, (_, i) =>
  new Intl.DateTimeFormat("id-ID", { month: "short" }).format(new Date(2020, i, 1)),
);

function formatRange(startISO: string, endISO: string): string {
  return `${ID_FMT.format(new Date(startISO))} – ${ID_FMT_FULL.format(new Date(endISO))}`;
}

function historyLabel(entry: HistoryEntry): string {
  const after = entry.after ?? {};
  const before = entry.before ?? {};
  switch (entry.action) {
    case "create":
      return "Membuat aktivitas";
    case "delete":
      return "Menghapus aktivitas";
    case "update": {
      if (before.status !== after.status)
        return `Status: ${STATUS_LABELS[before.status as ActivityStatus] ?? "-"} → ${STATUS_LABELS[after.status as ActivityStatus] ?? "-"}`;
      if (before.name !== after.name) return "Mengubah nama aktivitas";
      if (before.note !== after.note) return "Memperbarui catatan";
      return "Memperbarui aktivitas";
    }
    case "checklist_add":
      return `Checklist ditambah: ${String(after.text ?? "")}`;
    case "checklist_update":
      if (typeof after.is_done === "boolean")
        return after.is_done ? "Checklist ditandai selesai" : "Checklist dibatalkan";
      return "Checklist diubah";
    case "checklist_remove":
      return `Checklist dihapus: ${String(before.text ?? "")}`;
    case "attachment_add":
      return `Lampiran ditambah: ${String(after.filename ?? "")}`;
    case "attachment_remove":
      return `Lampiran dihapus: ${String(before.filename ?? "")}`;
    default:
      return entry.action;
  }
}

/* ---- main component ------------------------------------------------------ */

export function WeeklyKpi({
  userName,
  userRole,
  userId,
}: {
  userName: string;
  userRole: string;
  userId: string;
}) {
  const canTeam = ["supervisor", "manager", "admin"].includes(userRole);
  const [mode, setMode] = useState<"mine" | "team" | "templates">("mine");

  if (!canTeam) return <MyKpi userName={userName} />;

  return (
    <div className="wk-shell">
      <div className="wk-mode-tabs" role="tablist" aria-label="Mode KPI">
        <button type="button" role="tab" aria-selected={mode === "mine"} className={`wk-mode-tab ${mode === "mine" ? "is-active" : ""}`} onClick={() => setMode("mine")}>KPI Saya</button>
        <button type="button" role="tab" aria-selected={mode === "team"} className={`wk-mode-tab ${mode === "team" ? "is-active" : ""}`} onClick={() => setMode("team")}>KPI Tim</button>
        <button type="button" role="tab" aria-selected={mode === "templates"} className={`wk-mode-tab ${mode === "templates" ? "is-active" : ""}`} onClick={() => setMode("templates")}>Template Task</button>
      </div>
      {mode === "mine" ? <MyKpi userName={userName} /> : mode === "team" ? <TeamKpi currentUserId={userId} /> : <TemplateTask userRole={userRole} />}
    </div>
  );
}

function MyKpi({ userName }: { userName: string }) {
  const qc = useQueryClient();

  const [selectedWeekID, setSelectedWeekID] = useState<string | null>(null);
  const [openCardID, setOpenCardID] = useState<string | null>(null);
  const [statusMenuFor, setStatusMenuFor] = useState<string | null>(null);
  const [editingID, setEditingID] = useState<string | null>(null);
  const [draftName, setDraftName] = useState("");

  const weeksQuery = useQuery({
    queryKey: ["kpi-weeks"],
    queryFn: () => api<WeekSummary[]>("/api/v1/kpi/weeks"),
  });
  const weeks = weeksQuery.data ?? [];

  // Pilih minggu berjalan (paling atas) saat pertama termuat.
  useEffect(() => {
    if (!selectedWeekID && weeks.length) setSelectedWeekID(weeks[0].id);
  }, [weeks, selectedWeekID]);

  const activeWeekID = selectedWeekID ?? weeks[0]?.id ?? null;
  const weekQuery = useQuery({
    queryKey: ["kpi-week", activeWeekID],
    queryFn: () => api<WeekDetail>(`/api/v1/kpi/weeks/${activeWeekID}`),
    enabled: !!activeWeekID,
  });
  const week = weekQuery.data;
  const editable = !!week?.editable;

  const refresh = () => {
    qc.invalidateQueries({ queryKey: ["kpi-week"] });
    qc.invalidateQueries({ queryKey: ["kpi-weeks"] });
  };

  // --- mutations ------------------------------------------------------------

  const createActivity = useMutation({
    mutationFn: (name: string) =>
      api<Activity>(
        `/api/v1/kpi/weeks/${activeWeekID}/activities`,
        jsonInit("POST", { name }, true),
      ),
    onSuccess: (activity) => {
      setEditingID(activity.id);
      setDraftName(activity.name);
      refresh();
    },
  });
  const updateActivity = useMutation({
    mutationFn: (vars: { id: string; body: Partial<Pick<Activity, "name" | "status" | "note">> }) =>
      api<Activity>(`/api/v1/kpi/activities/${vars.id}`, jsonInit("PATCH", vars.body)),
    onSuccess: refresh,
  });
  const deleteActivity = useMutation({
    mutationFn: (id: string) => api(`/api/v1/kpi/activities/${id}`, { method: "DELETE" }),
    onSuccess: refresh,
  });
  const addChecklist = useMutation({
    mutationFn: (vars: { activityID: string; text: string }) =>
      api<Activity>(`/api/v1/kpi/activities/${vars.activityID}/checklist`, jsonInit("POST", { text: vars.text }, true)),
    onSuccess: refresh,
  });
  const updateChecklist = useMutation({
    mutationFn: (vars: { id: string; body: { is_done?: boolean; text?: string } }) =>
      api<Activity>(`/api/v1/kpi/checklist/${vars.id}`, jsonInit("PATCH", vars.body)),
    onSuccess: refresh,
  });
  const deleteChecklist = useMutation({
    mutationFn: (id: string) => api<Activity>(`/api/v1/kpi/checklist/${id}`, { method: "DELETE" }),
    onSuccess: refresh,
  });
  const uploadAttach = useMutation({
    mutationFn: (vars: { activityID: string; file: File }) => uploadAttachment(vars.activityID, vars.file),
    onSuccess: refresh,
  });
  const deleteAttach = useMutation({
    mutationFn: (id: string) => api<Activity>(`/api/v1/kpi/attachments/${id}`, { method: "DELETE" }),
    onSuccess: refresh,
  });

  // Tutup kartu dengan Escape.
  const openCard = week?.activities.find((a) => a.id === openCardID) ?? null;
  useEffect(() => {
    if (!openCard) return;
    const onKey = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpenCardID(null);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [openCard]);

  // --- inline add / rename --------------------------------------------------

  function finishEditing(activity: Activity) {
    const name = draftName.trim();
    setEditingID((cur) => (cur === activity.id ? null : cur));
    if (!name) {
      deleteActivity.mutate(activity.id);
    } else if (name !== activity.name) {
      updateActivity.mutate({ id: activity.id, body: { name } });
    }
  }

  // --- render ---------------------------------------------------------------

  if (weeksQuery.isLoading) {
    return (
      <section className="weekly-kpi">
        <p className="wk-empty-inline" style={{ padding: "40px 2px" }}>Memuat KPI…</p>
      </section>
    );
  }
  if (weeksQuery.isError || !week) {
    return (
      <section className="weekly-kpi">
        <p className="wk-hint wk-hint-warn" style={{ padding: "40px 2px" }}>
          Gagal memuat data KPI. Coba muat ulang halaman.
        </p>
      </section>
    );
  }

  return (
    <section className="weekly-kpi" aria-labelledby="weekly-kpi-title">
      <header className="wk-header">
        <div className="wk-heading">
          <span className="wk-eyebrow">KPI Mingguan ({formatRange(week.week_start, week.week_end)})</span>
          <h1 id="weekly-kpi-title">KPI Saya</h1>
          <p>Rencana & pencapaian kerja mingguan {userName}.</p>
        </div>

        <WeekPicker weeks={weeks} selectedKey={week.id} onSelect={setSelectedWeekID} />
      </header>

      {/* Ringkasan + Target */}
      <div className="wk-top-grid">
        <article className="wk-summary-card">
          <span className="wk-card-label">Penyelesaian minggu ini</span>
          <div className="wk-progress-ring">
            <strong>{week.completion}%</strong>
          </div>
          <div className="wk-progress-bar" aria-hidden="true">
            <span style={{ width: `${week.completion}%` }} />
          </div>
          <small>
            {week.activity_count} aktivitas · {week.done_count} selesai
          </small>
        </article>

        <article className="wk-goals-card">
          <div className="wk-card-head">
            <span className="wk-card-label">Target dari supervisor</span>
            <span className="wk-readonly-pill">Hanya baca</span>
          </div>
          {week.goals.length ? (
            <ul className="wk-goals">
              {week.goals.map((goal) => (
                <li key={goal}>
                  <GoalIcon />
                  {goal}
                </li>
              ))}
            </ul>
          ) : (
            <p className="wk-empty-inline">Belum ada target yang ditetapkan supervisor.</p>
          )}
        </article>
      </div>

      {/* Review dari supervisor */}
      {week.review && (
        <article className="wk-review-card">
          <div className="wk-review-head">
            <div className="wk-review-avatar">{(week.review.by_name ?? "?").charAt(0)}</div>
            <div>
              <strong>{week.review.by_name ?? "Supervisor"}</strong>
              <span>{week.review.at ? ID_DATETIME.format(new Date(week.review.at)) : ""}</span>
            </div>
            <div className="wk-review-rating" aria-label={`Rating ${week.review.rating} dari 5`}>
              {[1, 2, 3, 4, 5].map((n) => (
                <Star key={n} filled={n <= week.review!.rating} />
              ))}
            </div>
          </div>
          {week.review.comment && <p>{week.review.comment}</p>}
        </article>
      )}

      {/* Banner minggu terkunci (read-only) */}
      {!editable && (
        <div className="wk-lock-banner" role="status">
          <LockIcon />
          <div>
            <strong>Minggu ini sudah terkunci</strong>
            <span>
              Minggu yang sudah lewat hanya bisa dibaca. Fitur ajukan izin edit ke
              supervisor akan menyusul.
            </span>
          </div>
        </div>
      )}

      {/* Grid aktivitas */}
      <section className="wk-grid-wrap" aria-label="Daftar aktivitas mingguan">
        <div className="wk-grid-toolbar">
          <h2>Aktivitas</h2>
          <div className="wk-toolbar-right">
            {editable && (
              <button
                type="button"
                className="wk-btn wk-btn-ghost"
                onClick={() => createActivity.mutate("")}
              >
                + Tambah baris
              </button>
            )}
          </div>
        </div>

        <div className="wk-grid" role="table">
          <div className="wk-row wk-row-head" role="row">
            <span role="columnheader" className="wk-col-no">#</span>
            <span role="columnheader">Nama aktivitas</span>
            <span role="columnheader" className="wk-col-status">Status</span>
          </div>

          {week.activities.map((activity, index) => {
            const statusMenuOpen = statusMenuFor === activity.id;
            return (
              <div className="wk-row-group" key={activity.id}>
                <div className="wk-row" role="row">
                  <span role="cell" className="wk-col-no">{index + 1}</span>

                  <span role="cell" className="wk-cell-name">
                    <div className="wk-name-wrap">
                      {editable && editingID === activity.id ? (
                        <input
                          className="wk-input"
                          autoFocus
                          value={draftName}
                          placeholder="Tulis nama aktivitas…"
                          onChange={(e) => setDraftName(e.target.value)}
                          onBlur={() => finishEditing(activity)}
                          onKeyDown={(e) => {
                            if (e.key === "Enter") {
                              e.preventDefault();
                              const name = draftName.trim();
                              if (name && name !== activity.name)
                                updateActivity.mutate({ id: activity.id, body: { name } });
                              if (name) createActivity.mutate("");
                              else finishEditing(activity);
                            } else if (e.key === "Escape") {
                              e.preventDefault();
                              finishEditing(activity);
                            }
                          }}
                        />
                      ) : (
                        <button
                          type="button"
                          className="wk-name-open"
                          title={editable && !activity.name ? "Isi nama aktivitas" : "Buka kartu aktivitas"}
                          onClick={() => {
                            if (editable && !activity.name) {
                              setDraftName("");
                              setEditingID(activity.id);
                            } else {
                              setOpenCardID(activity.id);
                            }
                          }}
                        >
                          {activity.name ? (
                            activity.name
                          ) : (
                            <span className="wk-name-empty">
                              {editable ? "Beri nama aktivitas…" : "—"}
                            </span>
                          )}
                        </button>
                      )}
                      {(activity.checklist_total > 0 || activity.attachment_count > 0) && (
                        <div className="wk-row-meta">
                          {activity.checklist_total > 0 && (
                            <span
                              className={`wk-meta-chip ${activity.checklist_done === activity.checklist_total ? "is-complete" : ""}`}
                              title="Checklist"
                            >
                              <CheckSquareIcon />
                              {activity.checklist_done}/{activity.checklist_total}
                            </span>
                          )}
                          {activity.attachment_count > 0 && (
                            <span className="wk-meta-chip" title="Lampiran">
                              <PaperclipIcon />
                              {activity.attachment_count}
                            </span>
                          )}
                        </div>
                      )}
                      <button
                        type="button"
                        className="wk-card-open-btn"
                        title="Buka kartu aktivitas"
                        aria-label="Buka kartu aktivitas"
                        onClick={() => setOpenCardID(activity.id)}
                      >
                        <ExpandIcon />
                      </button>
                    </div>
                  </span>

                  <span role="cell" className="wk-col-status">
                    <div className="wk-status-anchor">
                      <span className={`wk-status-badge status-${activity.status}`}>
                        {STATUS_LABELS[activity.status]}
                        {editable && (
                          <button
                            type="button"
                            className="wk-status-kebab"
                            aria-label="Ubah status"
                            aria-haspopup="menu"
                            aria-expanded={statusMenuOpen}
                            onClick={() => setStatusMenuFor(statusMenuOpen ? null : activity.id)}
                          >
                            <ChevronIcon open={statusMenuOpen} />
                          </button>
                        )}
                      </span>
                      {editable && statusMenuOpen && (
                        <>
                          <button
                            type="button"
                            className="wk-status-backdrop"
                            aria-label="Tutup menu status"
                            onClick={() => setStatusMenuFor(null)}
                          />
                          <ul className="wk-status-menu" role="menu">
                            {STATUS_ORDER.map((s) => (
                              <li key={s} role="none">
                                <button
                                  type="button"
                                  role="menuitem"
                                  className={`wk-status-opt ${s === activity.status ? "is-current" : ""}`}
                                  onClick={() => {
                                    if (s !== activity.status)
                                      updateActivity.mutate({ id: activity.id, body: { status: s } });
                                    setStatusMenuFor(null);
                                  }}
                                >
                                  <span className={`wk-status-dot status-${s}`} aria-hidden="true" />
                                  {STATUS_LABELS[s]}
                                  {s === activity.status && (
                                    <span className="wk-status-check">
                                      <CheckIcon />
                                    </span>
                                  )}
                                </button>
                              </li>
                            ))}
                          </ul>
                        </>
                      )}
                    </div>
                  </span>
                </div>
              </div>
            );
          })}

          {week.activities.length === 0 && (
            <div className="wk-grid-empty">
              Belum ada aktivitas.{" "}
              {editable && (
                <button type="button" className="wk-link" onClick={() => createActivity.mutate("")}>
                  Tambah baris pertama
                </button>
              )}
            </div>
          )}
        </div>

        {editable && (
          <button type="button" className="wk-add-row-foot" onClick={() => createActivity.mutate("")}>
            + Tambah aktivitas &nbsp;
            <span className="wk-add-row-hint">ketik nama, <kbd>Enter</kbd> untuk baris berikutnya</span>
          </button>
        )}
      </section>

      {/* Kartu detail aktivitas */}
      {openCard && (
        <ActivityCard
          activity={openCard}
          editable={editable}
          onClose={() => setOpenCardID(null)}
          onStatus={(status) => updateActivity.mutate({ id: openCard.id, body: { status } })}
          onName={(name) => updateActivity.mutate({ id: openCard.id, body: { name } })}
          onNote={(note) => updateActivity.mutate({ id: openCard.id, body: { note } })}
          onToggleChecklist={(item) => updateChecklist.mutate({ id: item.id, body: { is_done: !item.is_done } })}
          onAddChecklist={(text) => addChecklist.mutate({ activityID: openCard.id, text })}
          onRemoveChecklist={(itemID) => deleteChecklist.mutate(itemID)}
          onUpload={(file) => uploadAttach.mutate({ activityID: openCard.id, file })}
          onRemoveAttachment={(attID) => deleteAttach.mutate(attID)}
          onDelete={() => {
            deleteActivity.mutate(openCard.id);
            setOpenCardID(null);
          }}
        />
      )}
    </section>
  );
}

/* ---- KPI Tim (supervisor/manager/admin) --------------------------------- */

type TeamMember = {
  user: { id: string; name: string; role: string; team: string | null };
  week_id: string | null;
  has_week: boolean;
  activity_count: number;
  done_count: number;
  completion: number;
};
type TeamResponse = { week_start: string; members: TeamMember[] };

function TeamKpi({ currentUserId }: { currentUserId: string }) {
  void currentUserId;
  const qc = useQueryClient();
  const [weekStart, setWeekStart] = useState(() => toISODate(startOfWeek(new Date())));
  const [openStaff, setOpenStaff] = useState<{ id: string; name: string; weekId: string } | null>(null);
  const [openActivityID, setOpenActivityID] = useState<string | null>(null);

  const teamQuery = useQuery({
    queryKey: ["kpi-team", weekStart],
    queryFn: () => api<TeamResponse>(`/api/v1/kpi/team?week_start=${weekStart}`),
  });
  const staffWeekQuery = useQuery({
    queryKey: ["kpi-user-week", openStaff?.id, openStaff?.weekId],
    queryFn: () => api<WeekDetail>(`/api/v1/kpi/users/${openStaff!.id}/weeks/${openStaff!.weekId}`),
    enabled: !!openStaff?.weekId,
  });

  const members = teamQuery.data?.members ?? [];
  const staffWeek = staffWeekQuery.data;
  const openActivity = staffWeek?.activities.find((a) => a.id === openActivityID) ?? null;

  useEffect(() => {
    if (!openActivity) return;
    const onKey = (e: KeyboardEvent) => { if (e.key === "Escape") setOpenActivityID(null); };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [openActivity]);

  const weekEnd = toISODate(addDays(new Date(weekStart), 6));

  return (
    <section className="weekly-kpi" aria-labelledby="weekly-kpi-title">
      <header className="wk-header">
        <div className="wk-heading">
          <span className="wk-eyebrow">KPI Mingguan ({formatRange(weekStart, weekEnd)})</span>
          <h1 id="weekly-kpi-title">KPI Tim</h1>
          <p>Pencapaian mingguan staff yang Anda awasi.</p>
        </div>
        <WeekPicker weeks={[]} selectedKey={weekStart} onSelect={setWeekStart} anyWeek />
      </header>

      {openStaff ? (
        <div className="wk-drill">
          <button
            type="button"
            className="wk-link wk-drill-back"
            onClick={() => { setOpenStaff(null); setOpenActivityID(null); }}
          >
            ← Kembali ke daftar tim
          </button>
          <h2 className="wk-drill-title">{openStaff.name}</h2>
          {staffWeek && (
            <StaffManagePanel
              userId={openStaff.id}
              weekId={openStaff.weekId}
              initialGoals={staffWeek.goals}
              initialReview={staffWeek.review ?? null}
              onSaved={() => {
                qc.invalidateQueries({ queryKey: ["kpi-user-week"] });
                qc.invalidateQueries({ queryKey: ["kpi-team"] });
              }}
            />
          )}
          {staffWeekQuery.isLoading ? (
            <p className="wk-empty-inline">Memuat KPI staff…</p>
          ) : !staffWeek ? (
            <p className="wk-hint wk-hint-warn">Gagal memuat KPI staff.</p>
          ) : (
            <div className="wk-grid" role="table">
              <div className="wk-row wk-row-head" role="row">
                <span role="columnheader" className="wk-col-no">#</span>
                <span role="columnheader">Nama aktivitas</span>
                <span role="columnheader" className="wk-col-status">Status</span>
              </div>
              {staffWeek.activities.map((activity, index) => (
                <div className="wk-row-group" key={activity.id}>
                  <div className="wk-row" role="row">
                    <span role="cell" className="wk-col-no">{index + 1}</span>
                    <span role="cell" className="wk-cell-name">
                      <div className="wk-name-wrap">
                        <button type="button" className="wk-name-open" onClick={() => setOpenActivityID(activity.id)}>
                          {activity.name || <span className="wk-name-empty">—</span>}
                        </button>
                        {(activity.checklist_total > 0 || activity.attachment_count > 0) && (
                          <div className="wk-row-meta">
                            {activity.checklist_total > 0 && (
                              <span className={`wk-meta-chip ${activity.checklist_done === activity.checklist_total ? "is-complete" : ""}`} title="Checklist">
                                <CheckSquareIcon />{activity.checklist_done}/{activity.checklist_total}
                              </span>
                            )}
                            {activity.attachment_count > 0 && (
                              <span className="wk-meta-chip" title="Lampiran"><PaperclipIcon />{activity.attachment_count}</span>
                            )}
                          </div>
                        )}
                      </div>
                    </span>
                    <span role="cell" className="wk-col-status">
                      <span className={`wk-status-tag status-${activity.status}`}>{STATUS_LABELS[activity.status]}</span>
                    </span>
                  </div>
                </div>
              ))}
              {staffWeek.activities.length === 0 && (
                <div className="wk-grid-empty">Belum ada aktivitas pada minggu ini.</div>
              )}
            </div>
          )}
        </div>
      ) : (
        <div className="wk-team">
          {teamQuery.isLoading ? (
            <p className="wk-empty-inline">Memuat tim…</p>
          ) : teamQuery.isError ? (
            <p className="wk-hint wk-hint-warn">Gagal memuat data tim.</p>
          ) : members.length === 0 ? (
            <p className="wk-empty-inline">Belum ada staff yang diawasi pada lingkup Anda.</p>
          ) : (
            <div className="wk-team-table" role="table">
              <div className="wk-team-row wk-team-head" role="row">
                <span role="columnheader">Staff</span>
                <span role="columnheader">Tim</span>
                <span role="columnheader" className="wk-team-num">Aktivitas</span>
                <span role="columnheader">Penyelesaian</span>
              </div>
              {members.map((m) => (
                <button
                  key={m.user.id}
                  type="button"
                  className="wk-team-row"
                  disabled={!m.has_week}
                  onClick={() => m.has_week && m.week_id && setOpenStaff({ id: m.user.id, name: m.user.name, weekId: m.week_id })}
                  title={m.has_week ? `Lihat KPI ${m.user.name}` : "Belum ada KPI minggu ini"}
                >
                  <span className="wk-team-staff">
                    <span className="wk-team-avatar">{m.user.name.charAt(0).toUpperCase()}</span>
                    <span className="wk-team-staff-info">
                      <strong>{m.user.name}</strong>
                      <small>{m.user.role}</small>
                    </span>
                  </span>
                  <span className="wk-team-cell">{m.user.team ?? "—"}</span>
                  <span className="wk-team-cell wk-team-num">{m.has_week ? `${m.done_count}/${m.activity_count}` : "—"}</span>
                  <span className="wk-team-completion">
                    {m.has_week ? (
                      <>
                        <span className="wk-team-bar" aria-hidden="true"><span style={{ width: `${m.completion}%` }} /></span>
                        <b>{m.completion}%</b>
                      </>
                    ) : (
                      <span className="wk-team-empty">Belum ada KPI</span>
                    )}
                  </span>
                </button>
              ))}
            </div>
          )}
        </div>
      )}

      {openActivity && openStaff && (
        <ActivityCard
          activity={openActivity}
          editable={false}
          onClose={() => setOpenActivityID(null)}
          onName={() => {}}
          onStatus={() => {}}
          onNote={() => {}}
          onToggleChecklist={() => {}}
          onAddChecklist={() => {}}
          onRemoveChecklist={() => {}}
          onUpload={() => {}}
          onRemoveAttachment={() => {}}
          onDelete={() => {}}
          historyUrl={`/api/v1/kpi/users/${openStaff.id}/activities/${openActivity.id}/history`}
        />
      )}
    </section>
  );
}

function StaffManagePanel({
  userId,
  weekId,
  initialGoals,
  initialReview,
  onSaved,
}: {
  userId: string;
  weekId: string;
  initialGoals: string[];
  initialReview: ReviewData | null;
  onSaved: () => void;
}) {
  const [goalsText, setGoalsText] = useState(initialGoals.join("\n"));
  const [rating, setRating] = useState(initialReview?.rating ?? 0);
  const [comment, setComment] = useState(initialReview?.comment ?? "");
  useEffect(() => setGoalsText(initialGoals.join("\n")), [initialGoals]);
  useEffect(() => { setRating(initialReview?.rating ?? 0); setComment(initialReview?.comment ?? ""); }, [initialReview]);

  const saveGoals = useMutation({
    mutationFn: () => api<WeekDetail>(`/api/v1/kpi/users/${userId}/weeks/${weekId}/goals`,
      jsonInit("PUT", { goals: goalsText.split("\n").map((g) => g.trim()).filter(Boolean) })),
    onSuccess: onSaved,
    onError: (e) => window.alert((e as Error)?.message ?? "Gagal menyimpan target"),
  });
  const saveReview = useMutation({
    mutationFn: () => api<WeekDetail>(`/api/v1/kpi/users/${userId}/weeks/${weekId}/review`,
      jsonInit("PUT", { rating, comment })),
    onSuccess: onSaved,
    onError: (e) => window.alert((e as Error)?.message ?? "Gagal menyimpan review"),
  });

  return (
    <div className="wk-manage">
      <div className="wk-manage-col">
        <span className="wk-detail-label"><GoalIcon /> Target (goals)</span>
        <textarea
          className="wk-card-note"
          rows={3}
          value={goalsText}
          placeholder="Satu target per baris…"
          onChange={(e) => setGoalsText(e.target.value)}
        />
        <button type="button" className="wk-btn wk-btn-ghost" disabled={saveGoals.isPending} onClick={() => saveGoals.mutate()}>
          Simpan target
        </button>
      </div>
      <div className="wk-manage-col">
        <span className="wk-detail-label">Review & rating</span>
        <div className="wk-rate-row" role="radiogroup" aria-label="Rating">
          {[1, 2, 3, 4, 5].map((n) => (
            <button
              key={n}
              type="button"
              className={`wk-rate-star ${n <= rating ? "filled" : ""}`}
              aria-label={`${n} bintang`}
              aria-checked={n === rating}
              role="radio"
              onClick={() => setRating(n)}
            >
              <Star filled={n <= rating} />
            </button>
          ))}
        </div>
        <textarea
          className="wk-card-note"
          rows={2}
          value={comment}
          placeholder="Catatan review…"
          onChange={(e) => setComment(e.target.value)}
        />
        <button type="button" className="wk-btn wk-btn-primary" disabled={saveReview.isPending || rating < 1} onClick={() => saveReview.mutate()}>
          Simpan review
        </button>
      </div>
    </div>
  );
}

/* ---- Template Task mingguan (supervisor/admin) --------------------------- */

type TaskTemplate = {
  id: string;
  title: string;
  note: string;
  default_checklist: string[];
  target_type: "team" | "users";
  team_id: string | null;
  team_name: string | null;
  targets: { id: string; name: string }[];
  is_active: boolean;
};
type TeamRow = { id: string; name: string };
type UserRow = { id: string; name: string; role: string; team_id: string | null };

function TemplateTask({ userRole }: { userRole: string }) {
  const qc = useQueryClient();
  const isAdminOrManager = userRole === "admin" || userRole === "manager";
  const templatesQ = useQuery({ queryKey: ["kpi-templates"], queryFn: () => api<TaskTemplate[]>("/api/v1/kpi/task-templates") });
  const teamsQ = useQuery({ queryKey: ["org-teams"], queryFn: () => api<TeamRow[]>("/api/v1/teams") });
  const usersQ = useQuery({ queryKey: ["org-users"], queryFn: () => api<UserRow[]>("/api/v1/users") });

  const [open, setOpen] = useState(false);
  const [title, setTitle] = useState("");
  const [note, setNote] = useState("");
  const [checklistText, setChecklistText] = useState("");
  const [targetType, setTargetType] = useState<"team" | "users">("team");
  const [teamId, setTeamId] = useState("");
  const [userIds, setUserIds] = useState<string[]>([]);

  const refresh = () => qc.invalidateQueries({ queryKey: ["kpi-templates"] });
  const reset = () => { setTitle(""); setNote(""); setChecklistText(""); setTargetType("team"); setTeamId(""); setUserIds([]); setOpen(false); };

  const create = useMutation({
    mutationFn: () => api<TaskTemplate>("/api/v1/kpi/task-templates", jsonInit("POST", {
      title: title.trim(),
      note: note.trim(),
      default_checklist: checklistText.split("\n").map((s) => s.trim()).filter(Boolean),
      target_type: targetType,
      ...(targetType === "team" ? { team_id: teamId } : { user_ids: userIds }),
    }, true)),
    onSuccess: () => { reset(); refresh(); },
    onError: (e) => window.alert((e as Error)?.message ?? "Gagal membuat template"),
  });
  const toggle = useMutation({
    mutationFn: (v: { id: string; is_active: boolean }) => api<TaskTemplate>(`/api/v1/kpi/task-templates/${v.id}`, jsonInit("PATCH", { is_active: v.is_active })),
    onSuccess: refresh,
  });
  const remove = useMutation({
    mutationFn: (id: string) => api(`/api/v1/kpi/task-templates/${id}`, { method: "DELETE" }),
    onSuccess: refresh,
  });

  const templates = templatesQ.data ?? [];
  const teams = teamsQ.data ?? [];
  const users = usersQ.data ?? [];
  const canSubmit = title.trim() !== "" && (targetType === "team" ? teamId !== "" : userIds.length > 0);

  return (
    <section className="weekly-kpi" aria-labelledby="weekly-kpi-title">
      <header className="wk-header">
        <div className="wk-heading">
          <span className="wk-eyebrow">KPI Mingguan</span>
          <h1 id="weekly-kpi-title">Template Task Mingguan</h1>
          <p>Task berulang yang otomatis muncul di KPI staff setiap minggu.</p>
        </div>
        <button type="button" className="wk-btn wk-btn-primary" onClick={() => setOpen((o) => !o)}>
          {open ? "Tutup" : "+ Buat template"}
        </button>
      </header>

      {open && (
        <div className="wk-tpl-form">
          <label className="wk-field"><span>Judul task</span>
            <input className="wk-input wk-tpl-input" value={title} placeholder="mis. Laporan harian" onChange={(e) => setTitle(e.target.value)} /></label>
          <label className="wk-field"><span>Catatan (opsional)</span>
            <textarea className="wk-card-note" rows={2} value={note} onChange={(e) => setNote(e.target.value)} /></label>
          <label className="wk-field"><span>Checklist default (satu per baris)</span>
            <textarea className="wk-card-note" rows={3} value={checklistText} placeholder={"Langkah 1\nLangkah 2"} onChange={(e) => setChecklistText(e.target.value)} /></label>
          <div className="wk-field"><span>Sasaran</span>
            <div className="wk-tpl-target-type">
              <label><input type="radio" name="tt" checked={targetType === "team"} onChange={() => setTargetType("team")} /> Satu tim</label>
              <label><input type="radio" name="tt" checked={targetType === "users"} onChange={() => setTargetType("users")} /> User tertentu</label>
            </div>
          </div>
          {targetType === "team" ? (
            <label className="wk-field"><span>{isAdminOrManager ? "Tim" : "Tim Anda"}</span>
              <select className="wk-status-select" value={teamId} onChange={(e) => setTeamId(e.target.value)}>
                <option value="">— pilih tim —</option>
                {teams.map((t) => <option key={t.id} value={t.id}>{t.name}</option>)}
              </select></label>
          ) : (
            <div className="wk-field"><span>Pilih user</span>
              <div className="wk-tpl-users">
                {users.map((u) => (
                  <label key={u.id} className="wk-tpl-user">
                    <input type="checkbox" checked={userIds.includes(u.id)} onChange={(e) => setUserIds((prev) => e.target.checked ? [...prev, u.id] : prev.filter((x) => x !== u.id))} />
                    <span>{u.name} <small>{u.role}</small></span>
                  </label>
                ))}
              </div>
            </div>
          )}
          <div className="wk-modal-actions">
            <button type="button" className="wk-btn wk-btn-ghost" onClick={reset}>Batal</button>
            <button type="button" className="wk-btn wk-btn-primary" disabled={!canSubmit || create.isPending} onClick={() => create.mutate()}>Simpan template</button>
          </div>
        </div>
      )}

      <div className="wk-grid" role="table" style={{ marginTop: 12 }}>
        <div className="wk-row wk-row-head" role="row" style={{ gridTemplateColumns: "minmax(200px,2fr) minmax(140px,1fr) 120px 110px" }}>
          <span role="columnheader">Task</span>
          <span role="columnheader">Sasaran</span>
          <span role="columnheader">Status</span>
          <span role="columnheader">Aksi</span>
        </div>
        {templatesQ.isLoading ? (
          <div className="wk-grid-empty">Memuat…</div>
        ) : templates.length === 0 ? (
          <div className="wk-grid-empty">Belum ada template.</div>
        ) : templates.map((t) => (
          <div className="wk-row" role="row" key={t.id} style={{ gridTemplateColumns: "minmax(200px,2fr) minmax(140px,1fr) 120px 110px" }}>
            <span role="cell" className="wk-cell-name">
              <div className="wk-name-wrap">
                <span className="wk-static" style={{ fontWeight: 600 }}>{t.title || "—"}</span>
                {t.default_checklist.length > 0 && (
                  <span className="wk-meta-chip" title="Checklist default"><CheckSquareIcon />{t.default_checklist.length}</span>
                )}
              </div>
            </span>
            <span role="cell" className="wk-static">
              {t.target_type === "team" ? `Tim: ${t.team_name ?? "—"}` : `${t.targets.length} user`}
            </span>
            <span role="cell">
              <label className="wk-tpl-toggle">
                <input type="checkbox" checked={t.is_active} disabled={toggle.isPending} onChange={(e) => toggle.mutate({ id: t.id, is_active: e.target.checked })} />
                <span>{t.is_active ? "Aktif" : "Nonaktif"}</span>
              </label>
            </span>
            <span role="cell" className="wk-col-actions">
              <button type="button" className="wk-icon-btn wk-icon-danger" title="Hapus template" aria-label="Hapus template"
                onClick={() => { if (window.confirm(`Hapus template "${t.title}"?`)) remove.mutate(t.id); }}>
                <TrashIcon />
              </button>
            </span>
          </div>
        ))}
      </div>
    </section>
  );
}

/* ---- Kartu detail aktivitas --------------------------------------------- */

function ActivityCard({
  activity,
  editable,
  onClose,
  onName,
  onStatus,
  onNote,
  onToggleChecklist,
  onAddChecklist,
  onRemoveChecklist,
  onUpload,
  onRemoveAttachment,
  onDelete,
  historyUrl,
}: {
  activity: Activity;
  editable: boolean;
  onClose: () => void;
  onName: (name: string) => void;
  onStatus: (status: ActivityStatus) => void;
  onNote: (note: string) => void;
  onToggleChecklist: (item: ChecklistItem) => void;
  onAddChecklist: (text: string) => void;
  onRemoveChecklist: (itemID: string) => void;
  onUpload: (file: File) => void;
  onRemoveAttachment: (attID: string) => void;
  onDelete: () => void;
  historyUrl?: string;
}) {
  const fileRef = useRef<HTMLInputElement | null>(null);
  const [preview, setPreview] = useState<Attachment | null>(null);
  const [nameDraft, setNameDraft] = useState(activity.name);
  const [noteDraft, setNoteDraft] = useState(activity.note);
  useEffect(() => setNameDraft(activity.name), [activity.name]);
  useEffect(() => setNoteDraft(activity.note), [activity.note]);

  const histPath = historyUrl ?? `/api/v1/kpi/activities/${activity.id}/history`;
  const history = useQuery({
    queryKey: ["kpi-history", histPath],
    queryFn: () => api<HistoryEntry[]>(histPath),
  });

  const done = activity.checklist.filter((c) => c.is_done).length;
  const total = activity.checklist.length;
  const pct = total ? Math.round((done / total) * 100) : 0;

  return (
    <>
      <button type="button" className="wk-modal-backdrop" aria-label="Tutup kartu" onClick={onClose} />
      <section className="wk-card" role="dialog" aria-modal="true" aria-labelledby="wk-card-title">
        <header className="wk-card-head">
          <div className="wk-card-title-row">
            <span className={`wk-status-dot status-${activity.status}`} aria-hidden="true" />
            {editable ? (
              <input
                id="wk-card-title"
                className="wk-card-title-input"
                value={nameDraft}
                placeholder="Nama aktivitas…"
                autoFocus={!activity.name}
                onChange={(e) => setNameDraft(e.target.value)}
                onBlur={() => {
                  if (nameDraft.trim() !== activity.name) onName(nameDraft.trim());
                }}
              />
            ) : (
              <h3 id="wk-card-title" className="wk-card-title-static">{activity.name || "Aktivitas"}</h3>
            )}
          </div>
          <button type="button" className="wk-icon-btn" aria-label="Tutup" onClick={onClose}>×</button>
        </header>

        <div className="wk-card-body">
          <div className="wk-card-main">
            <div className="wk-card-meta-row">
              <div className="wk-card-field">
                <span className="wk-detail-label">Status</span>
                {editable ? (
                  <select
                    className={`wk-status-select status-${activity.status}`}
                    value={activity.status}
                    onChange={(e) => onStatus(e.target.value as ActivityStatus)}
                  >
                    {STATUS_ORDER.map((s) => (
                      <option key={s} value={s}>{STATUS_LABELS[s]}</option>
                    ))}
                  </select>
                ) : (
                  <span className={`wk-status-tag status-${activity.status}`}>{STATUS_LABELS[activity.status]}</span>
                )}
              </div>
            </div>

            <div className="wk-card-section">
              <span className="wk-detail-label">Catatan</span>
              {editable ? (
                <textarea
                  className="wk-card-note"
                  value={noteDraft}
                  rows={3}
                  placeholder="Tambahkan catatan / deskripsi…"
                  onChange={(e) => setNoteDraft(e.target.value)}
                  onBlur={() => {
                    if (noteDraft !== activity.note) onNote(noteDraft);
                  }}
                />
              ) : (
                <p className="wk-card-note-static">{activity.note || "—"}</p>
              )}
            </div>

            {/* Checklist */}
            <div className="wk-card-section">
              <div className="wk-section-head">
                <span className="wk-detail-label"><CheckSquareIcon /> Checklist</span>
                {total > 0 && <span className="wk-section-count">{pct}% · {done}/{total}</span>}
              </div>
              {total > 0 && (
                <div className="wk-card-progress" aria-hidden="true">
                  <span style={{ width: `${pct}%` }} />
                </div>
              )}
              <ul className="wk-checklist">
                {activity.checklist.map((item) => (
                  <li key={item.id}>
                    <label>
                      <input
                        type="checkbox"
                        checked={item.is_done}
                        disabled={!editable}
                        onChange={() => onToggleChecklist(item)}
                      />
                      <span className={item.is_done ? "is-done" : ""}>{item.text}</span>
                    </label>
                    {editable && (
                      <button
                        type="button"
                        className="wk-chk-remove"
                        aria-label="Hapus item"
                        onClick={() => onRemoveChecklist(item.id)}
                      >
                        ×
                      </button>
                    )}
                  </li>
                ))}
                {total === 0 && <li className="wk-empty-inline">Belum ada item checklist.</li>}
              </ul>
              {editable && <ChecklistAdder onAdd={onAddChecklist} />}
            </div>

            {/* Lampiran */}
            <div className="wk-card-section">
              <div className="wk-section-head">
                <span className="wk-detail-label"><PaperclipIcon /> Lampiran</span>
                {activity.attachments.length > 0 && (
                  <span className="wk-section-count">{activity.attachments.length} berkas</span>
                )}
              </div>
              <ul className="wk-attach-list">
                {activity.attachments.map((att) => {
                  const isImage = att.content_type.startsWith("image/");
                  const info = (
                    <span className="wk-attach-info">
                      <strong>{att.filename}</strong>
                      <small>{formatSize(att.size_bytes)} · {ID_DATETIME.format(new Date(att.created_at))}</small>
                    </span>
                  );
                  return (
                    <li key={att.id}>
                      {isImage ? (
                        <button type="button" className="wk-attach-item" onClick={() => setPreview(att)} title="Lihat gambar">
                          <span className="wk-attach-thumb">
                            <img src={attachmentUrl(att.id)} alt={att.filename} />
                          </span>
                          {info}
                        </button>
                      ) : (
                        <a href={attachmentUrl(att.id)} target="_blank" rel="noreferrer" className="wk-attach-item">
                          <span className="wk-attach-icon"><FileIcon /></span>
                          {info}
                        </a>
                      )}
                      {editable && (
                        <button
                          type="button"
                          className="wk-chk-remove"
                          aria-label="Hapus lampiran"
                          onClick={() => onRemoveAttachment(att.id)}
                        >
                          ×
                        </button>
                      )}
                    </li>
                  );
                })}
                {activity.attachments.length === 0 && <li className="wk-empty-inline">Belum ada lampiran.</li>}
              </ul>
              {editable && (
                <>
                  <input
                    ref={fileRef}
                    type="file"
                    className="wk-file-hidden"
                    accept="application/pdf,image/jpeg,image/png,image/webp"
                    onChange={(e) => {
                      const file = e.target.files?.[0];
                      if (file) onUpload(file);
                      e.target.value = "";
                    }}
                  />
                  <button type="button" className="wk-btn wk-btn-ghost wk-attach-btn" onClick={() => fileRef.current?.click()}>
                    <PaperclipIcon /> Unggah berkas
                  </button>
                </>
              )}
            </div>

            {editable && (
              <div className="wk-card-danger">
                <button type="button" className="wk-card-delete" onClick={onDelete}>
                  <TrashIcon /> Hapus aktivitas
                </button>
              </div>
            )}
          </div>

          {/* Audit trail */}
          <aside className="wk-card-aside">
            <span className="wk-detail-label"><HistoryIcon /> Audit trail</span>
            {history.isLoading ? (
              <p className="wk-empty-inline">Memuat riwayat…</p>
            ) : (history.data?.length ?? 0) === 0 ? (
              <p className="wk-empty-inline">Belum ada perubahan tercatat.</p>
            ) : (
              <ol className="wk-timeline">
                {history.data!.map((entry) => (
                  <li key={entry.id}>
                    <div className="wk-timeline-dot" aria-hidden="true" />
                    <div className="wk-timeline-body">
                      <strong>{historyLabel(entry)}</strong>
                      <small>
                        {entry.actor_name ?? "Sistem"} · {ID_DATETIME.format(new Date(entry.created_at))}
                      </small>
                    </div>
                  </li>
                ))}
              </ol>
            )}
          </aside>
        </div>
      </section>

      {preview && (
        <>
          <button type="button" className="wk-lightbox-backdrop" aria-label="Tutup pratinjau" onClick={() => setPreview(null)} />
          <div className="wk-lightbox" role="dialog" aria-modal="true">
            <img src={attachmentUrl(preview.id)} alt={preview.filename} />
            <div className="wk-lightbox-bar">
              <span className="wk-lightbox-name">{preview.filename}</span>
              <a href={attachmentUrl(preview.id)} download={preview.filename} className="wk-btn wk-btn-ghost">Unduh</a>
              <button type="button" className="wk-btn wk-btn-ghost" onClick={() => setPreview(null)}>Tutup</button>
            </div>
          </div>
        </>
      )}
    </>
  );
}

function ChecklistAdder({ onAdd }: { onAdd: (text: string) => void }) {
  const [text, setText] = useState("");
  const submit = () => {
    if (text.trim()) {
      onAdd(text.trim());
      setText("");
    }
  };
  return (
    <div className="wk-checklist-add">
      <input
        className="wk-input"
        value={text}
        placeholder="Tambah item checklist…"
        onChange={(e) => setText(e.target.value)}
        onKeyDown={(e) => {
          if (e.key === "Enter") {
            e.preventDefault();
            submit();
          }
        }}
      />
      <button type="button" className="wk-btn wk-btn-ghost" onClick={submit}>Tambah</button>
    </div>
  );
}

/* ---- Pemilih minggu inline (kotak "minggu ke-N dalam bulan") -------------- */

function WeekPicker({
  weeks,
  selectedKey,
  onSelect,
  anyWeek = false,
}: {
  weeks: WeekSummary[];
  selectedKey: string;
  onSelect: (key: string) => void;
  anyWeek?: boolean;
}) {
  const selectedStart = anyWeek
    ? selectedKey
    : weeks.find((w) => w.id === selectedKey)?.week_start ?? weeks[0]?.week_start ?? toISODate(startOfWeek(new Date()));
  const [cursor, setCursor] = useState(() => new Date(selectedStart));
  const [monthPickerOpen, setMonthPickerOpen] = useState(false);
  const [pickYear, setPickYear] = useState(() => cursor.getFullYear());
  const todayISO = toISODate(new Date());

  const monthStart = new Date(cursor.getFullYear(), cursor.getMonth(), 1);
  // Minggu ke-N = minggu (Senin–Minggu) yang HARI SENIN-nya jatuh di bulan ini.
  let firstMonday = startOfWeek(monthStart);
  if (firstMonday.getMonth() !== cursor.getMonth()) firstMonday = addDays(firstMonday, 7);

  const byMonday = new Map(weeks.map((w) => [w.week_start, w]));
  const boxes: Array<{ number: number; iso: string; plan?: WeekSummary; isCurrent: boolean }> = [];
  for (let monday = firstMonday, n = 1; monday.getMonth() === cursor.getMonth(); monday = addDays(monday, 7), n++) {
    const iso = toISODate(monday);
    const endISO = toISODate(addDays(monday, 6));
    boxes.push({ number: n, iso, plan: byMonday.get(iso), isCurrent: iso <= todayISO && todayISO <= endISO });
  }

  const toggleMonthPicker = () =>
    setMonthPickerOpen((open) => {
      if (!open) setPickYear(cursor.getFullYear());
      return !open;
    });

  return (
    <section className="wk-weekpicker" aria-label="Pilih minggu">
      <div className="wk-weekpicker-head">
        <div className="wk-monthpick-anchor">
          <button
            type="button"
            className="wk-month-btn"
            aria-haspopup="dialog"
            aria-expanded={monthPickerOpen}
            onClick={toggleMonthPicker}
          >
            {ID_MONTH.format(cursor)}
            <ChevronIcon open={monthPickerOpen} />
          </button>
          {monthPickerOpen && (
            <>
              <button
                type="button"
                className="wk-cal-backdrop"
                aria-label="Tutup pilih bulan"
                onClick={() => setMonthPickerOpen(false)}
              />
              <div className="wk-monthpick" role="dialog" aria-label="Pilih bulan dan tahun">
                <div className="wk-monthpick-head">
                  <button type="button" className="wk-cal-nav" aria-label="Tahun sebelumnya" onClick={() => setPickYear((y) => y - 1)}>‹</button>
                  <strong>{pickYear}</strong>
                  <button type="button" className="wk-cal-nav" aria-label="Tahun berikutnya" onClick={() => setPickYear((y) => y + 1)}>›</button>
                </div>
                <div className="wk-monthpick-grid">
                  {MONTHS_SHORT.map((label, index) => {
                    const active = cursor.getFullYear() === pickYear && cursor.getMonth() === index;
                    return (
                      <button
                        key={label}
                        type="button"
                        className={`wk-monthpick-cell ${active ? "is-active" : ""}`}
                        onClick={() => {
                          setCursor(new Date(pickYear, index, 1));
                          setMonthPickerOpen(false);
                        }}
                      >
                        {label}
                      </button>
                    );
                  })}
                </div>
              </div>
            </>
          )}
        </div>
      </div>

      <div className="wk-weeks-row">
        {boxes.map((box) => {
          const selectable = anyWeek || !!box.plan;
          const active = anyWeek ? box.iso === selectedKey : !!box.plan && box.plan.id === selectedKey;
          const count = box.plan?.activity_count ?? 0;
          const endISO = toISODate(addDays(new Date(box.iso), 6));
          return (
            <button
              key={box.iso}
              type="button"
              className={`wk-week-box ${active ? "is-active" : ""} ${selectable ? "is-selectable" : "is-empty"} ${box.isCurrent && !active ? "is-current" : ""}`}
              disabled={!selectable}
              onClick={() => (anyWeek ? onSelect(box.iso) : box.plan && onSelect(box.plan.id))}
              title={box.plan ? `Minggu ${box.number} · ${formatRange(box.plan.week_start, box.plan.week_end)} · ${count} aktivitas` : `Minggu ${box.number} · ${formatRange(box.iso, endISO)}`}
            >
              <span className="wk-week-num">{box.number}</span>
              {count > 0 && <b className="wk-week-count" title={`${count} aktivitas`}>{count}</b>}
            </button>
          );
        })}
      </div>
    </section>
  );
}

/* ---- ikon inline -------------------------------------------------------- */

function LockIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <rect x="5" y="11" width="14" height="9" rx="2" />
      <path d="M8 11V8a4 4 0 0 1 8 0v3" />
    </svg>
  );
}
function GoalIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <circle cx="12" cy="12" r="8" />
      <circle cx="12" cy="12" r="4" />
      <circle cx="12" cy="12" r="1" />
    </svg>
  );
}
function CheckIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <path d="m5 13 4 4L19 7" />
    </svg>
  );
}
function CheckSquareIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <rect x="4" y="4" width="16" height="16" rx="3" />
      <path d="m8.5 12 2.5 2.5L16 9" />
    </svg>
  );
}
function PaperclipIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <path d="M21 11.5 12.5 20a5 5 0 0 1-7-7l8-8a3.5 3.5 0 0 1 5 5l-8 8a2 2 0 0 1-3-3l7.5-7.5" />
    </svg>
  );
}
function FileIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" />
      <path d="M14 3v5h5" />
    </svg>
  );
}
function ExpandIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5" />
    </svg>
  );
}
function HistoryIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <path d="M3 12a9 9 0 1 0 3-6.7L3 8" />
      <path d="M3 4v4h4" />
      <path d="M12 8v4l3 2" />
    </svg>
  );
}
function TrashIcon() {
  return (
    <svg className="wk-ico" viewBox="0 0 24 24" aria-hidden="true">
      <path d="M4 7h16M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2m-9 0 1 13a1 1 0 0 0 1 1h8a1 1 0 0 0 1-1l1-13" />
    </svg>
  );
}
function ChevronIcon({ open }: { open: boolean }) {
  return (
    <svg className={`wk-ico wk-chevron ${open ? "open" : ""}`} viewBox="0 0 24 24" aria-hidden="true">
      <path d="m7 10 5 5 5-5" />
    </svg>
  );
}
function Star({ filled }: { filled: boolean }) {
  return (
    <svg className={`wk-star ${filled ? "filled" : ""}`} viewBox="0 0 24 24" aria-hidden="true">
      <path d="m12 3 2.6 5.3 5.9.9-4.3 4.1 1 5.8L12 17l-5.2 2.7 1-5.8L3.5 9.9l5.9-.9Z" />
    </svg>
  );
}
