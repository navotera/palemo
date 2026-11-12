-- Weekly KPI (core): per-user weekly plan, activities, checklist items, attachments.
-- Follows tenant-isolation conventions: tenant_id on every table, UNIQUE (tenant_id, id)
-- plus composite tenant foreign keys as a cross-tenant backstop. Audit trail reuses the
-- existing append-only audit_events table.

CREATE TABLE kpi_weeks (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL REFERENCES tenants(id),
    user_id uuid NOT NULL,
    team_id uuid,
    week_start date NOT NULL,
    week_end date NOT NULL,
    goals jsonb NOT NULL DEFAULT '[]'::jsonb,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, id),
    UNIQUE (tenant_id, user_id, week_start),
    CONSTRAINT kpi_weeks_tenant_user_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id),
    CONSTRAINT kpi_weeks_tenant_team_fk FOREIGN KEY (tenant_id, team_id) REFERENCES teams (tenant_id, id)
);
CREATE INDEX kpi_weeks_tenant_id_idx ON kpi_weeks (tenant_id);
CREATE INDEX kpi_weeks_tenant_user_idx ON kpi_weeks (tenant_id, user_id, week_start DESC);

CREATE TABLE kpi_activities (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL REFERENCES tenants(id),
    week_id uuid NOT NULL,
    user_id uuid NOT NULL,
    name text NOT NULL DEFAULT '',
    status text NOT NULL DEFAULT 'not_started' CHECK (status IN ('not_started','in_progress','done','blocked')),
    note text NOT NULL DEFAULT '',
    position integer NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    deleted_at timestamptz,
    UNIQUE (tenant_id, id),
    CONSTRAINT kpi_activities_tenant_week_fk FOREIGN KEY (tenant_id, week_id) REFERENCES kpi_weeks (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT kpi_activities_tenant_user_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
);
CREATE INDEX kpi_activities_tenant_id_idx ON kpi_activities (tenant_id);
CREATE INDEX kpi_activities_tenant_week_idx ON kpi_activities (tenant_id, week_id, position);

CREATE TABLE kpi_checklist_items (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL REFERENCES tenants(id),
    activity_id uuid NOT NULL,
    text text NOT NULL,
    is_done boolean NOT NULL DEFAULT false,
    position integer NOT NULL DEFAULT 0,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    deleted_at timestamptz,
    UNIQUE (tenant_id, id),
    CONSTRAINT kpi_checklist_items_tenant_activity_fk FOREIGN KEY (tenant_id, activity_id) REFERENCES kpi_activities (tenant_id, id) ON DELETE CASCADE
);
CREATE INDEX kpi_checklist_items_tenant_id_idx ON kpi_checklist_items (tenant_id);
CREATE INDEX kpi_checklist_items_tenant_activity_idx ON kpi_checklist_items (tenant_id, activity_id, position);

CREATE TABLE kpi_attachments (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL REFERENCES tenants(id),
    activity_id uuid NOT NULL,
    filename text NOT NULL,
    content_type text NOT NULL CHECK (content_type IN ('application/pdf','image/jpeg','image/png','image/webp')),
    size_bytes bigint NOT NULL CHECK (size_bytes > 0 AND size_bytes <= 10485760),
    content bytea NOT NULL,
    uploaded_by uuid REFERENCES users(id),
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    deleted_at timestamptz,
    CONSTRAINT kpi_attachments_tenant_activity_fk FOREIGN KEY (tenant_id, activity_id) REFERENCES kpi_activities (tenant_id, id) ON DELETE CASCADE
);
CREATE INDEX kpi_attachments_tenant_id_idx ON kpi_attachments (tenant_id);
CREATE INDEX kpi_attachments_tenant_activity_idx ON kpi_attachments (tenant_id, activity_id, created_at DESC);
