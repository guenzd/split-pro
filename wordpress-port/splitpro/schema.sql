CREATE TABLE IF NOT EXISTS {prefix}splitpro_groups (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(191) NOT NULL,
  default_currency CHAR(3) NULL,
  avatar_text VARCHAR(3) CHARACTER SET utf8mb4 NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  source_system VARCHAR(32) NULL,
  source_id VARCHAR(191) NULL,
  archived_at DATETIME(6) NULL,
  created_at DATETIME(6) NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY source_record (source_system, source_id),
  KEY creator (created_by),
  KEY archived (archived_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_group_default_splits (
  group_id BIGINT UNSIGNED NOT NULL,
  split_type VARCHAR(32) NOT NULL,
  shares TEXT NOT NULL,
  created_at DATETIME(6) NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (group_id),
  FOREIGN KEY (group_id)
    REFERENCES {prefix}splitpro_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_group_members (
  group_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  joined_at DATETIME(6) NOT NULL,
  PRIMARY KEY (group_id, user_id),
  KEY member_groups (user_id, group_id),
  FOREIGN KEY (group_id)
    REFERENCES {prefix}splitpro_groups (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_imported_people (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_system VARCHAR(32) NOT NULL,
  source_id VARCHAR(191) NOT NULL,
  display_name VARCHAR(191) NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY source_person (source_system, source_id),
  KEY display_name (display_name)
) ENGINE=InnoDB AUTO_INCREMENT=1000000000;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_expenses (
  id CHAR(36) NOT NULL,
  name VARCHAR(191) NOT NULL,
  category VARCHAR(64) NOT NULL DEFAULT 'general',
  split_type VARCHAR(32) NOT NULL DEFAULT 'EQUAL',
  group_id BIGINT UNSIGNED NULL,
  paid_by BIGINT UNSIGNED NOT NULL,
  added_by BIGINT UNSIGNED NOT NULL,
  source_system VARCHAR(32) NULL,
  source_id VARCHAR(191) NULL,
  repeat_interval VARCHAR(32) NULL,
  next_repeat DATETIME(6) NULL,
  repeat_anchor_day SMALLINT NULL,
  recurrence_template LONGTEXT NULL,
  recurring_id CHAR(36) NULL,
  recurrence_at DATETIME(6) NULL,
  currency CHAR(3) NOT NULL,
  amount BIGINT NOT NULL,
  original_currency CHAR(3) NULL,
  original_amount BIGINT NULL,
  exchange_rate DECIMAL(20,10) NULL,
  exchange_rate_date DATE NULL,
  expense_date DATETIME(6) NOT NULL,
  deleted_at DATETIME(6) NULL,
  deleted_by BIGINT UNSIGNED NULL,
  updated_by BIGINT UNSIGNED NULL,
  edit_lock_token CHAR(36) NULL,
  edit_lock_user_id BIGINT UNSIGNED NULL,
  edit_lock_until BIGINT UNSIGNED NULL,
  created_at DATETIME(6) NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY source_record (source_system, source_id),
  UNIQUE KEY recurring_occurrence (recurring_id, recurrence_at),
  KEY group_date_currency (group_id, expense_date, currency),
  KEY deleted_date (deleted_at, expense_date),
  KEY activity_date (deleted_at, created_at, id),
  KEY due_recurrence (repeat_interval, next_repeat),
  KEY payer (paid_by),
  FOREIGN KEY (group_id)
    REFERENCES {prefix}splitpro_groups (id) ON DELETE SET NULL,
  FOREIGN KEY (recurring_id)
    REFERENCES {prefix}splitpro_expenses (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_expense_participants (
  expense_id CHAR(36) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  amount BIGINT NOT NULL,
  PRIMARY KEY (expense_id, user_id),
  KEY participant_expense (user_id, expense_id),
  FOREIGN KEY (expense_id)
    REFERENCES {prefix}splitpro_expenses (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_expense_payers (
  expense_id CHAR(36) NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  amount BIGINT NOT NULL,
  PRIMARY KEY (expense_id, user_id),
  KEY payer_expense (user_id, expense_id),
  FOREIGN KEY (expense_id)
    REFERENCES {prefix}splitpro_expenses (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_expense_attachments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  expense_id CHAR(36) NOT NULL,
  uploaded_by BIGINT UNSIGNED NULL,
  original_name VARCHAR(191) NOT NULL,
  mime_type VARCHAR(64) NOT NULL,
  file_size BIGINT UNSIGNED NOT NULL,
  file_data MEDIUMBLOB NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  KEY expense_created (expense_id, created_at),
  FOREIGN KEY (expense_id)
    REFERENCES {prefix}splitpro_expenses (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_expense_notes (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  expense_id CHAR(36) NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  author_name VARCHAR(191) NOT NULL,
  body TEXT NOT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  KEY expense_created (expense_id, created_at),
  FOREIGN KEY (expense_id)
    REFERENCES {prefix}splitpro_expenses (id) ON DELETE CASCADE,
  FOREIGN KEY (user_id)
    REFERENCES {prefix}users (ID) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS {prefix}splitpro_audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  group_id BIGINT UNSIGNED NOT NULL,
  expense_id CHAR(36) NULL,
  actor_user_id BIGINT UNSIGNED NULL,
  actor_name VARCHAR(191) NOT NULL,
  action VARCHAR(64) NOT NULL,
  summary VARCHAR(191) NOT NULL,
  details LONGTEXT NOT NULL,
  comment TEXT NULL,
  created_at DATETIME(6) NOT NULL,
  PRIMARY KEY (id),
  KEY group_activity (group_id, created_at, id),
  KEY expense_activity (expense_id, created_at, id)
) ENGINE=InnoDB;
