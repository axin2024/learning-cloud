CREATE TABLE IF NOT EXISTS workshop_rooms (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    name VARCHAR(160) NOT NULL,
    stations INT UNSIGNED NOT NULL,
    UNIQUE KEY room_scope (tenant_id,id),
    UNIQUE KEY room_code (tenant_id,code),
    FOREIGN KEY (tenant_id) REFERENCES tenants(id),
    CHECK (stations BETWEEN 1 AND 10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workshop_sessions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tenant_id BIGINT UNSIGNED NOT NULL,
    cohort_id BIGINT UNSIGNED NOT NULL,
    room_id BIGINT UNSIGNED NOT NULL,
    instructor_id BIGINT UNSIGNED NOT NULL,
    reference VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    item_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(160) NOT NULL,
    starts_at DATETIME(6) NOT NULL,
    ends_at DATETIME(6) NOT NULL,
    checkin_opens DATETIME(6) NOT NULL,
    checkin_closes DATETIME(6) NOT NULL,
    checkout_opens DATETIME(6) NOT NULL,
    checkout_closes DATETIME(6) NOT NULL,
    seats INT UNSIGNED NOT NULL,
    is_makeup BOOLEAN NOT NULL,
    digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    state ENUM('scheduled','cancelled') NOT NULL DEFAULT 'scheduled',
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    cancelled_by BIGINT UNSIGNED,
    cancel_reason VARCHAR(600),
    UNIQUE KEY session_scope (tenant_id,id),
    UNIQUE KEY session_reference (tenant_id,cohort_id,reference),
    KEY cohort_calendar (tenant_id,cohort_id,state,starts_at),
    KEY teacher_calendar (tenant_id,instructor_id,state,starts_at),
    KEY room_calendar (tenant_id,room_id,state,starts_at),
    FOREIGN KEY (tenant_id,cohort_id) REFERENCES cohorts(tenant_id,id),
    FOREIGN KEY (tenant_id,room_id) REFERENCES workshop_rooms(tenant_id,id),
    FOREIGN KEY (tenant_id,instructor_id) REFERENCES accounts(tenant_id,id),
    FOREIGN KEY (tenant_id,cancelled_by) REFERENCES accounts(tenant_id,id),
    CHECK (starts_at<ends_at AND checkin_opens<=checkin_closes AND checkout_opens<=checkout_closes AND checkin_closes<=checkout_opens),
    CHECK (seats BETWEEN 1 AND 10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workshop_invitations (
    tenant_id BIGINT UNSIGNED NOT NULL,
    enrollment_id BIGINT UNSIGNED NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    state ENUM('pending','confirmed','expired','withdrawn') NOT NULL DEFAULT 'pending',
    responded_at DATETIME(6),
    PRIMARY KEY (tenant_id,enrollment_id),
    KEY invitation_expiry (state,expires_at),
    FOREIGN KEY (tenant_id,enrollment_id) REFERENCES enrollments(tenant_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
