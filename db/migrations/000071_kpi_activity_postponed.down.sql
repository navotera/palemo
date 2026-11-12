UPDATE kpi_activities SET status = 'not_started' WHERE status = 'postponed';
ALTER TABLE kpi_activities DROP CONSTRAINT kpi_activities_status_check;
ALTER TABLE kpi_activities ADD CONSTRAINT kpi_activities_status_check
    CHECK (status IN ('not_started','in_progress','done','blocked'));
