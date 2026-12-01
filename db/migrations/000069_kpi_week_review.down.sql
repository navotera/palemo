ALTER TABLE kpi_weeks
    DROP COLUMN IF EXISTS review_by,
    DROP COLUMN IF EXISTS review_rating,
    DROP COLUMN IF EXISTS review_comment,
    DROP COLUMN IF EXISTS reviewed_at;
