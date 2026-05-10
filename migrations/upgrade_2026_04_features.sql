-- Migración para BD existente (ejecutar en phpMyAdmin)
-- Añade:
-- 1) Cierre automático: loans.closed_at
-- 2) Reporte de caja: loan_months.payment_date
-- 3) Historial de cambios: audit_logs

ALTER TABLE loans
  ADD COLUMN closed_at DATETIME NULL DEFAULT NULL AFTER active;

ALTER TABLE loan_months
  ADD COLUMN payment_date DATE NULL DEFAULT NULL AFTER payment;

CREATE TABLE IF NOT EXISTS audit_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NULL,
  action VARCHAR(50) NOT NULL,
  entity_type VARCHAR(50) NOT NULL,
  entity_id VARCHAR(50) NULL,
  old_data LONGTEXT NULL,
  new_data LONGTEXT NULL,
  ip_address VARCHAR(64) NULL,
  user_agent VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_created_at (created_at),
  KEY idx_audit_entity (entity_type, entity_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------- Deudas fijas / cuentas por cobrar ----------------
CREATE TABLE IF NOT EXISTS fixed_debts (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id INT UNSIGNED NULL,
  debtor_name VARCHAR(120) NULL,
  title VARCHAR(160) NOT NULL,
  description TEXT NULL,
  amount_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  due_date DATE NULL,
  status ENUM('open','closed') NOT NULL DEFAULT 'open',
  closed_at DATETIME NULL DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_fixed_debts_client (client_id),
  KEY idx_fixed_debts_status (status),
  CONSTRAINT fk_fixed_debts_client
    FOREIGN KEY (client_id) REFERENCES clients(id)
    ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fixed_debt_payments (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  debt_id INT UNSIGNED NOT NULL,
  payment_date DATE NOT NULL,
  amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  note VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_fdp_debt (debt_id),
  KEY idx_fdp_date (payment_date),
  CONSTRAINT fk_fixed_debt_payments_debt
    FOREIGN KEY (debt_id) REFERENCES fixed_debts(id)
    ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
