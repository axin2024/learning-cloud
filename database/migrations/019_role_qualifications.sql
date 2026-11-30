CREATE TABLE IF NOT EXISTS qualification_policies (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    role_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    effective_on DATE NOT NULL,
    path_id BIGINT UNSIGNED NOT NULL,
    rubric_id BIGINT UNSIGNED NOT NULL,
    training_days SMALLINT UNSIGNED NOT NULL,
    lead_days SMALLINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NOT NULL,
    approved_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY qual_policy_scope (tenant_id,company_id,id),
    UNIQUE KEY qual_policy_revision (tenant_id,company_id,role_code,revision),
    KEY qual_policy_effective (tenant_id,company_id,role_code,effective_on,revision),
    FOREIGN KEY (tenant_id,company_id) REFERENCES companies(tenant_id,id),
    FOREIGN KEY (tenant_id,path_id) REFERENCES learning_paths(tenant_id,id),
    FOREIGN KEY (tenant_id,rubric_id) REFERENCES rubric_revisions(tenant_id,id),
    FOREIGN KEY (tenant_id,approved_by) REFERENCES accounts(tenant_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qualification_policy_rubrics (
    tenant_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    policy_id BIGINT UNSIGNED NOT NULL,
    rubric_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (tenant_id,company_id,policy_id,rubric_id),
    FOREIGN KEY (tenant_id,company_id,policy_id) REFERENCES qualification_policies(tenant_id,company_id,id),
    FOREIGN KEY (tenant_id,rubric_id) REFERENCES rubric_revisions(tenant_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qualification_role_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    event_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    learner_id BIGINT UNSIGNED NOT NULL,
    department_id BIGINT UNSIGNED NOT NULL,
    role_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    source_version BIGINT UNSIGNED NOT NULL,
    effective_on DATE NOT NULL,
    evidence_ref VARCHAR(160) NOT NULL,
    recorded_by BIGINT UNSIGNED NOT NULL,
    recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    disposition ENUM('accepted','review') NOT NULL,
    review_reason VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NULL,
    accepted_version BIGINT UNSIGNED GENERATED ALWAYS AS (IF(disposition='accepted',source_version,NULL)) STORED,
    UNIQUE KEY qual_event_key (tenant_id,company_id,event_key),
    UNIQUE KEY qual_event_version (tenant_id,company_id,learner_id,accepted_version),
    UNIQUE KEY qual_event_scope (tenant_id,company_id,id),
    KEY qual_event_effective (tenant_id,company_id,learner_id,disposition,effective_on,source_version),
    FOREIGN KEY (tenant_id,company_id,department_id) REFERENCES company_departments(tenant_id,company_id,id),
    FOREIGN KEY (tenant_id,learner_id) REFERENCES accounts(tenant_id,id),
    FOREIGN KEY (tenant_id,recorded_by) REFERENCES accounts(tenant_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qualification_exemptions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    role_event_id BIGINT UNSIGNED NOT NULL,
    policy_id BIGINT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    ends_before DATE NOT NULL,
    reason VARCHAR(500) NOT NULL,
    evidence_ref VARCHAR(160) NOT NULL,
    approved_by BIGINT UNSIGNED NOT NULL,
    approved_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY qual_exemption_start (tenant_id,company_id,role_event_id,policy_id,starts_on),
    FOREIGN KEY (tenant_id,company_id,role_event_id) REFERENCES qualification_role_events(tenant_id,company_id,id),
    FOREIGN KEY (tenant_id,company_id,policy_id) REFERENCES qualification_policies(tenant_id,company_id,id),
    FOREIGN KEY (tenant_id,approved_by) REFERENCES accounts(tenant_id,id),
    CHECK (starts_on<ends_before)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS qualification_tasks (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    company_id BIGINT UNSIGNED NOT NULL,
    learner_id BIGINT UNSIGNED NOT NULL,
    policy_id BIGINT UNSIGNED NOT NULL,
    role_event_id BIGINT UNSIGNED NOT NULL,
    cycle_key VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind ENUM('initial','retraining') NOT NULL,
    prior_credential_id BIGINT UNSIGNED NULL,
    completed_credential_id BIGINT UNSIGNED NULL,
    state ENUM('open','completed','closed') NOT NULL DEFAULT 'open',
    due_on DATE NOT NULL,
    opened_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    finished_at DATETIME(6) NULL,
    UNIQUE KEY qual_task_cycle (tenant_id,company_id,learner_id,policy_id,cycle_key),
    KEY qual_task_learner (tenant_id,learner_id,id),
    FOREIGN KEY (tenant_id,company_id,policy_id) REFERENCES qualification_policies(tenant_id,company_id,id),
    FOREIGN KEY (tenant_id,company_id,role_event_id) REFERENCES qualification_role_events(tenant_id,company_id,id),
    FOREIGN KEY (tenant_id,learner_id) REFERENCES accounts(tenant_id,id),
    FOREIGN KEY (prior_credential_id) REFERENCES competency_credentials(id),
    FOREIGN KEY (completed_credential_id) REFERENCES competency_credentials(id)
) ENGINE=InnoDB;

ALTER TABLE competency_credentials ADD COLUMN expires_at DATETIME(6) NULL AFTER issued_at;
