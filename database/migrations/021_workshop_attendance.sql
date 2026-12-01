CREATE TABLE IF NOT EXISTS workshop_participants (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    session_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    mentor_id BIGINT UNSIGNED,
    group_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
    station VARCHAR(100),
    checklist JSON,
    assigned_by BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY participant_scope(tenant_id,id),
    UNIQUE KEY session_enrollment(tenant_id,session_id,enrollment_id),
    KEY student_workshops(tenant_id,enrollment_id,session_id),
    FOREIGN KEY(tenant_id,session_id) REFERENCES workshop_sessions(tenant_id,id),
    FOREIGN KEY(tenant_id,enrollment_id) REFERENCES enrollments(tenant_id,id),
    FOREIGN KEY(tenant_id,mentor_id) REFERENCES accounts(tenant_id,id),
    FOREIGN KEY(tenant_id,assigned_by) REFERENCES accounts(tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workshop_tickets (
    tenant_id BIGINT UNSIGNED NOT NULL,
    participant_id BIGINT UNSIGNED NOT NULL,
    direction ENUM('in','out') NOT NULL,
    session_revision INT UNSIGNED NOT NULL,
    token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY(tenant_id,participant_id,direction),
    FOREIGN KEY(tenant_id,participant_id) REFERENCES workshop_participants(tenant_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS workshop_marks (
    tenant_id BIGINT UNSIGNED NOT NULL,
    participant_id BIGINT UNSIGNED NOT NULL,
    direction ENUM('in','out') NOT NULL,
    marked_at DATETIME(6) NOT NULL,
    PRIMARY KEY(tenant_id,participant_id,direction),
    FOREIGN KEY(tenant_id,participant_id) REFERENCES workshop_participants(tenant_id,id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS workshop_attendance_notes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    participant_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind ENUM('dispute','correction') NOT NULL,
    reason VARCHAR(600) NOT NULL,
    evidence_ref VARCHAR(255) NOT NULL,
    corrected_in DATETIME(6),
    corrected_out DATETIME(6),
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY note_ref(tenant_id,participant_id,actor_id,reference),
    FOREIGN KEY(tenant_id,participant_id) REFERENCES workshop_participants(tenant_id,id),
    FOREIGN KEY(tenant_id,actor_id) REFERENCES accounts(tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workshop_observations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    participant_id BIGINT UNSIGNED NOT NULL,
    mentor_id BIGINT UNSIGNED NOT NULL,
    step_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    score INT UNSIGNED NOT NULL,
    observation VARCHAR(600) NOT NULL,
    evidence_ref VARCHAR(255) NOT NULL,
    digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    observed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY step_observation(tenant_id,participant_id,step_code),
    FOREIGN KEY(tenant_id,participant_id) REFERENCES workshop_participants(tenant_id,id),
    FOREIGN KEY(tenant_id,mentor_id) REFERENCES accounts(tenant_id,id),
    CHECK(score<=100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
