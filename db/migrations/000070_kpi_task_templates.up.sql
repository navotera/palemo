-- Recurring weekly task templates: supervisor/admin define tasks that auto-materialize
-- into each targeted staff member's current week as activities.

ALTER TABLE kpi_activities ADD COLUMN source_template_id uuid;
-- Prevent duplicate materialization of the same template in the same week.
CREATE UNIQUE INDEX kpi_activities_week_template_uq
    ON kpi_activities (tenant_id, week_id, source_template_id)
    WHERE source_template_id IS NOT NULL;

CREATE TABLE kpi_task_templates (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL REFERENCES tenants(id),
    created_by uuid REFERENCES users(id),
    title text NOT NULL,
    note text NOT NULL DEFAULT '',
    default_checklist jsonb NOT NULL DEFAULT '[]'::jsonb,
    target_type text NOT NULL CHECK (target_type IN ('team','users')),
    team_id uuid,
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamptz NOT NULL DEFAULT now(),
    updated_at timestamptz NOT NULL DEFAULT now(),
    deleted_at timestamptz,
    UNIQUE (tenant_id, id),
    CONSTRAINT kpi_task_templates_tenant_team_fk FOREIGN KEY (tenant_id, team_id) REFERENCES teams (tenant_id, id)
);
CREATE INDEX kpi_task_templates_tenant_id_idx ON kpi_task_templates (tenant_id);
CREATE INDEX kpi_task_templates_active_idx ON kpi_task_templates (tenant_id, is_active);

CREATE TABLE kpi_task_template_targets (
    id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
    tenant_id uuid NOT NULL REFERENCES tenants(id),
    template_id uuid NOT NULL,
    user_id uuid NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, template_id, user_id),
    CONSTRAINT kpi_ttt_tenant_template_fk FOREIGN KEY (tenant_id, template_id) REFERENCES kpi_task_templates (tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT kpi_ttt_tenant_user_fk FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id)
);
CREATE INDEX kpi_task_template_targets_template_idx ON kpi_task_template_targets (tenant_id, template_id);
CREATE INDEX kpi_task_template_targets_user_idx ON kpi_task_template_targets (tenant_id, user_id);
