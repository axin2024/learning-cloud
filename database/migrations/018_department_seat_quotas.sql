CREATE TABLE IF NOT EXISTS seat_department_quotas (
    tenant_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    pool_id BIGINT UNSIGNED NOT NULL,
    department_id BIGINT UNSIGNED NOT NULL,
    total INT UNSIGNED NOT NULL,
    PRIMARY KEY (tenant_id, pool_id, department_id),
    FOREIGN KEY (tenant_id, company_id, pool_id) REFERENCES seat_pools (tenant_id, company_id, id),
    FOREIGN KEY (tenant_id, company_id, department_id) REFERENCES company_departments (tenant_id, company_id, id),
    CHECK (total > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
