-- Add "postponed" (Ditunda) status to weekly KPI activities.
ALTER TABLE kpi_activities DROP CONSTRAINT kpi_activities_status_check;
ALTER TABLE kpi_activities ADD CONSTRAINT kpi_activities_status_check
    CHECK (status IN ('not_started','in_progress','done','blocked','postponed'));
