-- Scheduled attempts have no guest data. Dates and timestamps use UTC.
CREATE TABLE IF NOT EXISTS job_attempts (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 run_day DATE NOT NULL,
 script VARCHAR(64) NOT NULL,
 origin VARCHAR(12) NOT NULL,
 state VARCHAR(16) NOT NULL,
 started_at DATETIME NOT NULL,
 finished_at DATETIME NULL,
 duration_ms INT UNSIGNED NULL,
 http_code SMALLINT UNSIGNED NULL,
 INDEX idx_day_job (run_day,script,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Only requests that exceeded a budget write here. No SQL text or parameters.
CREATE TABLE IF NOT EXISTS slow_endpoints (
 day_utc DATE NOT NULL,
 route VARCHAR(100) NOT NULL,
 breaches INT UNSIGNED NOT NULL DEFAULT 1,
 max_query_ms INT UNSIGNED NOT NULL,
 max_request_ms INT UNSIGNED NOT NULL,
 PRIMARY KEY(day_utc,route)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
