CREATE TABLE IF NOT EXISTS workshop_completions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    reviewer_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    reason VARCHAR(600) NOT NULL,
    evidence JSON NOT NULL,
    digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    completed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY completion_scope(tenant_id,id),
    UNIQUE KEY one_completion(tenant_id,enrollment_id),
    FOREIGN KEY(tenant_id,enrollment_id) REFERENCES enrollments(tenant_id,id),
    FOREIGN KEY(tenant_id,reviewer_id) REFERENCES accounts(tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workshop_credential_sources (
    tenant_id BIGINT UNSIGNED NOT NULL,
    credential_id BIGINT UNSIGNED NOT NULL,
    completion_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY(tenant_id,credential_id),
    KEY graduate_credentials(tenant_id,completion_id),
    FOREIGN KEY(credential_id) REFERENCES competency_credentials(id),
    FOREIGN KEY(tenant_id,completion_id) REFERENCES workshop_completions(tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workshop_completion_sessions (
    tenant_id BIGINT UNSIGNED NOT NULL,
    completion_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY(tenant_id,completion_id,session_id),
    KEY credited_session(tenant_id,session_id),
    FOREIGN KEY(tenant_id,completion_id) REFERENCES workshop_completions(tenant_id,id),
    FOREIGN KEY(tenant_id,session_id) REFERENCES workshop_sessions(tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
