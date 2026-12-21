CREATE DATABASE IF NOT EXISTS ledger_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE ledger_db;

-- Users Table
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    failed_attempts INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Projects Table
CREATE TABLE IF NOT EXISTS projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_code VARCHAR(50) DEFAULT '',
    title VARCHAR(255) NOT NULL,
    location VARCHAR(255) DEFAULT '',
    contractor VARCHAR(255) DEFAULT '',
    contract_amount DECIMAL(15, 2) DEFAULT 0.00,
    target_margin_pct DECIMAL(5, 2) DEFAULT 20.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Billings Table
CREATE TABLE IF NOT EXISTS billings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    billing_name VARCHAR(255) DEFAULT '',
    scope_of_work TEXT NULL,
    billing_number VARCHAR(100) DEFAULT '',
    billing_date DATE NULL,
    accomplishment DECIMAL(5, 2) DEFAULT 0.00,
    net DECIMAL(15, 2) DEFAULT 0.00,
    collection_date DATE NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Expenses Table
CREATE TABLE IF NOT EXISTS expenses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    billing_id INT NULL,
    expense_date DATE NOT NULL,
    description VARCHAR(255) DEFAULT '',
    unit VARCHAR(50) DEFAULT '',
    qty DECIMAL(12, 2) DEFAULT 0.00,
    unit_cost DECIMAL(15, 2) DEFAULT 0.00,
    material_cost DECIMAL(15, 2) DEFAULT 0.00,
    labor_pct DECIMAL(5, 2) DEFAULT 0.00,
    equipment_cost DECIMAL(15, 2) DEFAULT 0.00,
    labor_cost DECIMAL(15, 2) DEFAULT 0.00,
    total_cost DECIMAL(15, 2) DEFAULT 0.00,
    remarks TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (billing_id) REFERENCES billings(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- Seed Default Admin User (Username: admin | Password: adminpassword)
INSERT INTO users (username, password_hash)
VALUES ('admin', '$2y$10$e0MYzXyjpJS7Pd0RVvHwHe1T9D5j2p90r7A7K6q2vGf8A9R3/82C6')
ON DUPLICATE KEY UPDATE id=id;
