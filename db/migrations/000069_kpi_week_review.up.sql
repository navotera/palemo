-- Supervisor review (rating + comment) per weekly KPI. Goals already live on kpi_weeks.goals.
ALTER TABLE kpi_weeks
    ADD COLUMN review_by uuid REFERENCES users(id),
    ADD COLUMN review_rating integer CHECK (review_rating BETWEEN 1 AND 5),
    ADD COLUMN review_comment text,
    ADD COLUMN reviewed_at timestamptz;
