DROP TABLE IF EXISTS kpi_task_template_targets;
DROP TABLE IF EXISTS kpi_task_templates;
DROP INDEX IF EXISTS kpi_activities_week_template_uq;
ALTER TABLE kpi_activities DROP COLUMN IF EXISTS source_template_id;
