<?php
/**
 * Schema upgrade v2: the full retail ERP + agentic AI tables.
 * Included at the end of migrate.php (uses its helpers). Idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); die('CLI only.'); }

$T = fn(string $name, string $body) => create_table($pdo, $name, "CREATE TABLE `$name` (\n$body\n) ENGINE=InnoDB");
$ID = '`id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
$NOW = '`created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP';

// ---- Product master data --------------------------------------------------
add_col($pdo, 'products', 'manufacturer', 'VARCHAR(120) DEFAULT NULL AFTER `brand`');
add_col($pdo, 'products', 'tax_class', "VARCHAR(30) NOT NULL DEFAULT 'standard'");
add_col($pdo, 'products', 'weight_kg', 'DECIMAL(9,3) DEFAULT NULL');
add_col($pdo, 'products', 'dimensions', 'VARCHAR(60) DEFAULT NULL');
add_col($pdo, 'products', 'warranty_months', 'INT NOT NULL DEFAULT 0');
add_col($pdo, 'products', 'warranty_terms', 'VARCHAR(255) DEFAULT NULL');
add_col($pdo, 'products', 'status', "VARCHAR(20) NOT NULL DEFAULT 'active'");
add_col($pdo, 'products', 'track_serial', 'TINYINT(1) NOT NULL DEFAULT 0');
add_col($pdo, 'product_variants', 'safety_stock', 'INT NOT NULL DEFAULT 0');
add_col($pdo, 'branches', 'type', "VARCHAR(12) NOT NULL DEFAULT 'store'");   // store | warehouse | online
add_col($pdo, 'branches', 'min_staff', 'INT NOT NULL DEFAULT 2');

// ---- Suppliers ------------------------------------------------------------
add_col($pdo, 'suppliers', 'supplier_type', "VARCHAR(20) NOT NULL DEFAULT 'distributor'");
add_col($pdo, 'suppliers', 'credit_limit', 'DECIMAL(14,2) DEFAULT NULL');
add_col($pdo, 'suppliers', 'lead_time_days', 'INT NOT NULL DEFAULT 7');
$T('supplier_contacts', "$ID, `supplier_id` INT UNSIGNED NOT NULL, `name` VARCHAR(100) NOT NULL, `role` VARCHAR(80), `phone` VARCHAR(30), `email` VARCHAR(150),
  INDEX(`supplier_id`), FOREIGN KEY (`supplier_id`) REFERENCES `suppliers`(`id`) ON DELETE CASCADE");
$T('supplier_products', "`supplier_id` INT UNSIGNED NOT NULL, `variant_id` INT UNSIGNED NOT NULL, `unit_price` DECIMAL(12,2) NOT NULL, `supplier_sku` VARCHAR(60), `lead_time_days` INT DEFAULT NULL,
  `min_order_qty` INT NOT NULL DEFAULT 1, `is_preferred` TINYINT(1) NOT NULL DEFAULT 0, `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`supplier_id`,`variant_id`), INDEX(`variant_id`), FOREIGN KEY (`supplier_id`) REFERENCES `suppliers`(`id`) ON DELETE CASCADE, FOREIGN KEY (`variant_id`) REFERENCES `product_variants`(`id`) ON DELETE CASCADE");
$T('supplier_price_history', "$ID, `supplier_id` INT UNSIGNED NOT NULL, `variant_id` INT UNSIGNED NOT NULL, `price` DECIMAL(12,2) NOT NULL, `effective_date` DATE NOT NULL,
  INDEX(`supplier_id`,`variant_id`,`effective_date`)");

// ---- Procurement ------------------------------------------------------------
$T('purchase_requisitions', "$ID, `pr_number` VARCHAR(30) NOT NULL UNIQUE, `branch_id` INT UNSIGNED NOT NULL, `supplier_id` INT UNSIGNED DEFAULT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending', `source` VARCHAR(20) NOT NULL DEFAULT 'manual', `reason` VARCHAR(255), `explanation` TEXT, `needed_by` DATE DEFAULT NULL,
  `total_amount` DECIMAL(14,2) NOT NULL DEFAULT 0, `po_id` INT UNSIGNED DEFAULT NULL, `requested_by` INT UNSIGNED DEFAULT NULL, `approved_by` INT UNSIGNED DEFAULT NULL,
  `approved_at` DATETIME DEFAULT NULL, `rejected_reason` VARCHAR(255), $NOW, INDEX(`status`), INDEX(`branch_id`)");
$T('purchase_requisition_items', "$ID, `requisition_id` INT UNSIGNED NOT NULL, `variant_id` INT UNSIGNED NOT NULL, `quantity` INT NOT NULL, `unit_cost` DECIMAL(12,2) NOT NULL,
  INDEX(`requisition_id`), FOREIGN KEY (`requisition_id`) REFERENCES `purchase_requisitions`(`id`) ON DELETE CASCADE, FOREIGN KEY (`variant_id`) REFERENCES `product_variants`(`id`)");
add_col($pdo, 'purchase_orders', 'sent_at', 'DATETIME DEFAULT NULL');
add_col($pdo, 'purchase_orders', 'confirmed_at', 'DATETIME DEFAULT NULL');
add_col($pdo, 'purchase_orders', 'confirmed_date', 'DATE DEFAULT NULL');
$T('supplier_invoices', "$ID, `invoice_number` VARCHAR(60) NOT NULL, `supplier_id` INT UNSIGNED NOT NULL, `branch_id` INT UNSIGNED NOT NULL, `po_id` INT UNSIGNED DEFAULT NULL, `grn_id` INT UNSIGNED DEFAULT NULL,
  `invoice_date` DATE NOT NULL, `due_date` DATE NOT NULL, `amount` DECIMAL(14,2) NOT NULL, `expected_amount` DECIMAL(14,2) DEFAULT NULL, `paid_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `status` VARCHAR(20) NOT NULL DEFAULT 'unpaid', `note` VARCHAR(255), `created_by` INT UNSIGNED DEFAULT NULL, $NOW,
  UNIQUE KEY `uniq_sup_inv` (`supplier_id`,`invoice_number`), INDEX(`status`,`due_date`), FOREIGN KEY (`supplier_id`) REFERENCES `suppliers`(`id`)");
$T('outbox', "$ID, `channel` VARCHAR(12) NOT NULL DEFAULT 'email', `recipient` VARCHAR(190) NOT NULL, `subject` VARCHAR(190), `body` TEXT NOT NULL, `status` VARCHAR(12) NOT NULL DEFAULT 'queued',
  `related_type` VARCHAR(30), `related_id` INT UNSIGNED, `error` VARCHAR(255), `created_by` INT UNSIGNED DEFAULT NULL, $NOW, `sent_at` DATETIME DEFAULT NULL, INDEX(`status`), INDEX(`related_type`,`related_id`)");

// ---- Inventory: transfer requests, reservations, serials, bins -----------
add_col($pdo, 'stock_transfers', 'requested_by', 'INT UNSIGNED DEFAULT NULL');
add_col($pdo, 'stock_transfers', 'approved_by', 'INT UNSIGNED DEFAULT NULL');
add_col($pdo, 'stock_transfers', 'dispatched_at', 'DATETIME DEFAULT NULL');
add_col($pdo, 'stock_transfers', 'order_id', 'INT UNSIGNED DEFAULT NULL');
$T('stock_reservations', "$ID, `variant_id` INT UNSIGNED NOT NULL, `branch_id` INT UNSIGNED NOT NULL, `quantity` INT NOT NULL, `ref_type` VARCHAR(20) NOT NULL, `ref_id` INT UNSIGNED NOT NULL,
  `status` VARCHAR(12) NOT NULL DEFAULT 'active', $NOW, INDEX(`variant_id`,`branch_id`,`status`), INDEX(`ref_type`,`ref_id`)");
$T('serial_numbers', "$ID, `variant_id` INT UNSIGNED NOT NULL, `serial` VARCHAR(80) NOT NULL, `branch_id` INT UNSIGNED NOT NULL, `status` VARCHAR(12) NOT NULL DEFAULT 'in_stock',
  `sale_id` INT UNSIGNED DEFAULT NULL, `warranty_until` DATE DEFAULT NULL, $NOW, UNIQUE KEY `uniq_serial` (`variant_id`,`serial`), INDEX(`serial`)");
$T('bins', "$ID, `branch_id` INT UNSIGNED NOT NULL, `code` VARCHAR(20) NOT NULL, `zone` VARCHAR(60), `description` VARCHAR(120), UNIQUE KEY `uniq_bin` (`branch_id`,`code`)");
$T('variant_bins', "`variant_id` INT UNSIGNED NOT NULL, `branch_id` INT UNSIGNED NOT NULL, `bin_id` INT UNSIGNED NOT NULL, PRIMARY KEY (`variant_id`,`branch_id`), INDEX(`bin_id`),
  FOREIGN KEY (`variant_id`) REFERENCES `product_variants`(`id`) ON DELETE CASCADE, FOREIGN KEY (`bin_id`) REFERENCES `bins`(`id`) ON DELETE CASCADE");

// ---- Omnichannel: sales channels and customer orders ----------------------
add_col($pdo, 'sales', 'channel', "VARCHAR(20) NOT NULL DEFAULT 'store'");
add_col($pdo, 'sales', 'salesperson_id', 'INT UNSIGNED DEFAULT NULL');
add_col($pdo, 'sales', 'order_id', 'INT UNSIGNED DEFAULT NULL');
add_col($pdo, 'sales', 'delivery_fee', 'DECIMAL(12,2) NOT NULL DEFAULT 0');
add_col($pdo, 'sales', 'promo_discount', 'DECIMAL(12,2) NOT NULL DEFAULT 0');
add_col($pdo, 'sales', 'coupon_code', 'VARCHAR(40) DEFAULT NULL');
add_col($pdo, 'sales', 'client_ref', 'VARCHAR(60) DEFAULT NULL');
add_index($pdo, 'sales', 'idx_client_ref', '`client_ref`');
add_index($pdo, 'sales', 'idx_channel', '`channel`, `sale_date`');
add_col($pdo, 'sale_items', 'promotion_id', 'INT UNSIGNED DEFAULT NULL');
$T('orders', "$ID, `order_number` VARCHAR(30) NOT NULL UNIQUE, `channel` VARCHAR(20) NOT NULL DEFAULT 'online', `customer_id` INT UNSIGNED DEFAULT NULL,
  `fulfilment_type` VARCHAR(12) NOT NULL DEFAULT 'delivery', `branch_id` INT UNSIGNED NOT NULL, `pickup_branch_id` INT UNSIGNED DEFAULT NULL, `status` VARCHAR(24) NOT NULL DEFAULT 'confirmed',
  `payment_status` VARCHAR(12) NOT NULL DEFAULT 'unpaid', `payment_method` VARCHAR(30) NOT NULL DEFAULT 'cash', `subtotal` DECIMAL(14,2) NOT NULL DEFAULT 0, `discount_amount` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `tax_amount` DECIMAL(14,2) NOT NULL DEFAULT 0, `delivery_fee` DECIMAL(12,2) NOT NULL DEFAULT 0, `total_amount` DECIMAL(14,2) NOT NULL DEFAULT 0, `coupon_code` VARCHAR(40),
  `contact_name` VARCHAR(150), `contact_phone` VARCHAR(30), `delivery_address` VARCHAR(255), `courier` VARCHAR(80), `tracking_no` VARCHAR(80), `due_date` DATE, `sale_id` INT UNSIGNED DEFAULT NULL,
  `parent_order_id` INT UNSIGNED DEFAULT NULL, `notes` VARCHAR(255), `created_by` INT UNSIGNED DEFAULT NULL, $NOW, `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX(`status`), INDEX(`branch_id`,`status`), INDEX(`customer_id`), INDEX(`due_date`)");
$T('order_items', "$ID, `order_id` INT UNSIGNED NOT NULL, `variant_id` INT UNSIGNED NOT NULL, `quantity` INT NOT NULL, `unit_price` DECIMAL(12,2) NOT NULL, `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0,
  `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0, `tax_amount` DECIMAL(12,2) NOT NULL DEFAULT 0, `line_total` DECIMAL(14,2) NOT NULL, `picked_qty` INT NOT NULL DEFAULT 0, `promotion_id` INT UNSIGNED DEFAULT NULL,
  INDEX(`order_id`), FOREIGN KEY (`order_id`) REFERENCES `orders`(`id`) ON DELETE CASCADE, FOREIGN KEY (`variant_id`) REFERENCES `product_variants`(`id`)");
$T('order_events', "$ID, `order_id` INT UNSIGNED NOT NULL, `status` VARCHAR(24) NOT NULL, `note` VARCHAR(255), `user_id` INT UNSIGNED DEFAULT NULL, $NOW, INDEX(`order_id`),
  FOREIGN KEY (`order_id`) REFERENCES `orders`(`id`) ON DELETE CASCADE");

// ---- Pricing, promotions, loyalty, marketing, service ---------------------
$T('price_rules', "$ID, `variant_id` INT UNSIGNED NOT NULL, `branch_id` INT UNSIGNED DEFAULT NULL, `channel` VARCHAR(20) DEFAULT NULL, `customer_group` VARCHAR(20) DEFAULT NULL, `price` DECIMAL(12,2) NOT NULL,
  `start_date` DATE DEFAULT NULL, `end_date` DATE DEFAULT NULL, `created_by` INT UNSIGNED DEFAULT NULL, $NOW, INDEX(`variant_id`), FOREIGN KEY (`variant_id`) REFERENCES `product_variants`(`id`) ON DELETE CASCADE");
$T('promotions', "$ID, `name` VARCHAR(150) NOT NULL, `type` VARCHAR(12) NOT NULL DEFAULT 'percent', `value` DECIMAL(12,2) NOT NULL DEFAULT 0, `buy_qty` INT NOT NULL DEFAULT 0, `get_qty` INT NOT NULL DEFAULT 0,
  `coupon_code` VARCHAR(40) DEFAULT NULL, `channel` VARCHAR(20) DEFAULT NULL, `branch_id` INT UNSIGNED DEFAULT NULL, `loyalty_only` TINYINT(1) NOT NULL DEFAULT 0, `min_spend` DECIMAL(12,2) NOT NULL DEFAULT 0,
  `start_date` DATE NOT NULL, `end_date` DATE NOT NULL, `status` VARCHAR(12) NOT NULL DEFAULT 'pending', `source` VARCHAR(12) NOT NULL DEFAULT 'manual', `note` VARCHAR(255),
  `created_by` INT UNSIGNED DEFAULT NULL, `approved_by` INT UNSIGNED DEFAULT NULL, `approved_at` DATETIME DEFAULT NULL, $NOW, INDEX(`status`,`start_date`,`end_date`)");
$T('promotion_items', "$ID, `promotion_id` INT UNSIGNED NOT NULL, `variant_id` INT UNSIGNED DEFAULT NULL, `category_id` INT UNSIGNED DEFAULT NULL, INDEX(`promotion_id`),
  FOREIGN KEY (`promotion_id`) REFERENCES `promotions`(`id`) ON DELETE CASCADE");
add_col($pdo, 'customers', 'customer_group', "VARCHAR(20) NOT NULL DEFAULT 'retail'");
add_col($pdo, 'customers', 'loyalty_member', 'TINYINT(1) NOT NULL DEFAULT 0');
add_col($pdo, 'customers', 'loyalty_points', 'INT NOT NULL DEFAULT 0');
add_col($pdo, 'customers', 'marketing_consent', 'TINYINT(1) NOT NULL DEFAULT 0');
add_col($pdo, 'customers', 'preferred_channel', "VARCHAR(12) NOT NULL DEFAULT 'sms'");
add_col($pdo, 'customers', 'preferences', 'VARCHAR(255) DEFAULT NULL');
$T('loyalty_transactions', "$ID, `customer_id` INT UNSIGNED NOT NULL, `type` VARCHAR(12) NOT NULL, `points` INT NOT NULL, `balance_after` INT NOT NULL, `sale_id` INT UNSIGNED DEFAULT NULL, `note` VARCHAR(190),
  `created_by` INT UNSIGNED DEFAULT NULL, $NOW, INDEX(`customer_id`)");
$T('campaigns', "$ID, `name` VARCHAR(150) NOT NULL, `segment` VARCHAR(40) NOT NULL, `segment_param` VARCHAR(100), `channel` VARCHAR(12) NOT NULL DEFAULT 'sms', `subject` VARCHAR(190), `message` TEXT NOT NULL,
  `status` VARCHAR(12) NOT NULL DEFAULT 'draft', `source` VARCHAR(12) NOT NULL DEFAULT 'manual', `audience_count` INT NOT NULL DEFAULT 0, `created_by` INT UNSIGNED DEFAULT NULL,
  `approved_by` INT UNSIGNED DEFAULT NULL, `sent_at` DATETIME DEFAULT NULL, $NOW");
$T('support_tickets', "$ID, `ticket_number` VARCHAR(30) NOT NULL UNIQUE, `branch_id` INT UNSIGNED NOT NULL DEFAULT 1, `customer_id` INT UNSIGNED DEFAULT NULL, `sale_id` INT UNSIGNED DEFAULT NULL,
  `type` VARCHAR(20) NOT NULL DEFAULT 'complaint', `priority` VARCHAR(10) NOT NULL DEFAULT 'normal', `status` VARCHAR(20) NOT NULL DEFAULT 'open', `subject` VARCHAR(190) NOT NULL, `description` TEXT,
  `assigned_to` INT UNSIGNED DEFAULT NULL, `due_date` DATE, `resolution` TEXT, `created_by` INT UNSIGNED DEFAULT NULL, $NOW, `resolved_at` DATETIME DEFAULT NULL, INDEX(`status`), INDEX(`customer_id`)");
$T('return_inspections', "$ID, `return_id` INT UNSIGNED DEFAULT NULL, `variant_id` INT UNSIGNED NOT NULL, `branch_id` INT UNSIGNED NOT NULL, `quantity` INT NOT NULL,
  `disposition` VARCHAR(20) NOT NULL DEFAULT 'pending', `note` VARCHAR(190), `inspected_by` INT UNSIGNED DEFAULT NULL, `inspected_at` DATETIME DEFAULT NULL, $NOW, INDEX(`disposition`)");

// ---- Cash shifts (drawer reconciliation) -----------------------------------
add_col($pdo, 'cash_shifts', 'branch_id', 'INT UNSIGNED NOT NULL DEFAULT 1');
add_col($pdo, 'cash_shifts', 'note', 'VARCHAR(255) DEFAULT NULL');
add_col($pdo, 'cash_shifts', 'difference', 'DECIMAL(12,2) DEFAULT NULL');
$T('shift_movements', "$ID, `shift_id` INT UNSIGNED NOT NULL, `type` VARCHAR(12) NOT NULL, `amount` DECIMAL(12,2) NOT NULL, `reason` VARCHAR(190), `created_by` INT UNSIGNED DEFAULT NULL, $NOW, INDEX(`shift_id`)");

// ---- Accounting -------------------------------------------------------------
$T('accounts', "$ID, `code` VARCHAR(10) NOT NULL UNIQUE, `name` VARCHAR(100) NOT NULL, `type` VARCHAR(12) NOT NULL, `is_system` TINYINT(1) NOT NULL DEFAULT 0");
$T('journal_entries', "$ID, `entry_date` DATE NOT NULL, `ref_type` VARCHAR(30) NOT NULL, `ref_id` INT UNSIGNED NOT NULL, `memo` VARCHAR(190), `branch_id` INT UNSIGNED NOT NULL DEFAULT 1,
  `created_by` INT UNSIGNED DEFAULT NULL, $NOW, UNIQUE KEY `uniq_ref` (`ref_type`,`ref_id`), INDEX(`entry_date`)");
$T('journal_lines', "$ID, `entry_id` INT UNSIGNED NOT NULL, `account_id` INT UNSIGNED NOT NULL, `debit` DECIMAL(14,2) NOT NULL DEFAULT 0, `credit` DECIMAL(14,2) NOT NULL DEFAULT 0, INDEX(`entry_id`), INDEX(`account_id`),
  FOREIGN KEY (`entry_id`) REFERENCES `journal_entries`(`id`) ON DELETE CASCADE, FOREIGN KEY (`account_id`) REFERENCES `accounts`(`id`)");
$T('bank_statement_lines', "$ID, `txn_date` DATE NOT NULL, `description` VARCHAR(190) NOT NULL, `amount` DECIMAL(14,2) NOT NULL, `matched_ref` VARCHAR(60) DEFAULT NULL, `reconciled_at` DATETIME DEFAULT NULL, `reconciled_by` INT UNSIGNED DEFAULT NULL, $NOW");
$T('fixed_assets', "$ID, `name` VARCHAR(150) NOT NULL, `category` VARCHAR(60), `branch_id` INT UNSIGNED NOT NULL DEFAULT 1, `purchase_date` DATE NOT NULL, `cost` DECIMAL(14,2) NOT NULL,
  `salvage_value` DECIMAL(14,2) NOT NULL DEFAULT 0, `life_months` INT NOT NULL DEFAULT 60, `status` VARCHAR(12) NOT NULL DEFAULT 'in_use', $NOW");
$T('budgets', "$ID, `period` CHAR(7) NOT NULL, `category` VARCHAR(40) NOT NULL, `amount` DECIMAL(14,2) NOT NULL, UNIQUE KEY `uniq_budget` (`period`,`category`)");

// ---- People: employees, rosters, attendance, leave, payroll ---------------
$T('employees', "$ID, `emp_no` VARCHAR(20) NOT NULL UNIQUE, `user_id` INT UNSIGNED DEFAULT NULL, `branch_id` INT UNSIGNED NOT NULL, `full_name` VARCHAR(120) NOT NULL, `department` VARCHAR(60) NOT NULL,
  `position` VARCHAR(80) NOT NULL, `phone` VARCHAR(30), `basic_salary` DECIMAL(12,2) NOT NULL DEFAULT 0, `allowance` DECIMAL(12,2) NOT NULL DEFAULT 0, `joined_date` DATE, `is_active` TINYINT(1) NOT NULL DEFAULT 1, $NOW, INDEX(`branch_id`)");
$T('roster', "$ID, `employee_id` INT UNSIGNED NOT NULL, `branch_id` INT UNSIGNED NOT NULL, `work_date` DATE NOT NULL, `start_time` TIME NOT NULL DEFAULT '09:00:00', `end_time` TIME NOT NULL DEFAULT '18:00:00',
  UNIQUE KEY `uniq_roster` (`employee_id`,`work_date`), INDEX(`work_date`,`branch_id`), FOREIGN KEY (`employee_id`) REFERENCES `employees`(`id`) ON DELETE CASCADE");
$T('attendance', "$ID, `employee_id` INT UNSIGNED NOT NULL, `work_date` DATE NOT NULL, `check_in` TIME DEFAULT NULL, `check_out` TIME DEFAULT NULL, `status` VARCHAR(12) NOT NULL DEFAULT 'present',
  UNIQUE KEY `uniq_att` (`employee_id`,`work_date`), FOREIGN KEY (`employee_id`) REFERENCES `employees`(`id`) ON DELETE CASCADE");
$T('leave_requests', "$ID, `employee_id` INT UNSIGNED NOT NULL, `from_date` DATE NOT NULL, `to_date` DATE NOT NULL, `type` VARCHAR(20) NOT NULL DEFAULT 'annual', `reason` VARCHAR(190), `status` VARCHAR(12) NOT NULL DEFAULT 'pending',
  `decided_by` INT UNSIGNED DEFAULT NULL, $NOW, FOREIGN KEY (`employee_id`) REFERENCES `employees`(`id`) ON DELETE CASCADE");
$T('payroll_runs', "$ID, `period` CHAR(7) NOT NULL UNIQUE, `status` VARCHAR(12) NOT NULL DEFAULT 'draft', `total_gross` DECIMAL(14,2) NOT NULL DEFAULT 0, `total_net` DECIMAL(14,2) NOT NULL DEFAULT 0,
  `total_employer` DECIMAL(14,2) NOT NULL DEFAULT 0, `created_by` INT UNSIGNED DEFAULT NULL, `paid_at` DATE DEFAULT NULL, $NOW");
$T('payslips', "$ID, `run_id` INT UNSIGNED NOT NULL, `employee_id` INT UNSIGNED NOT NULL, `basic` DECIMAL(12,2) NOT NULL, `allowance` DECIMAL(12,2) NOT NULL, `no_pay` DECIMAL(12,2) NOT NULL DEFAULT 0,
  `epf_employee` DECIMAL(12,2) NOT NULL, `epf_employer` DECIMAL(12,2) NOT NULL, `etf` DECIMAL(12,2) NOT NULL, `net_pay` DECIMAL(12,2) NOT NULL, INDEX(`run_id`),
  FOREIGN KEY (`run_id`) REFERENCES `payroll_runs`(`id`) ON DELETE CASCADE, FOREIGN KEY (`employee_id`) REFERENCES `employees`(`id`)");
$T('tasks', "$ID, `branch_id` INT UNSIGNED NOT NULL DEFAULT 1, `title` VARCHAR(190) NOT NULL, `detail` TEXT, `assigned_to` INT UNSIGNED DEFAULT NULL, `status` VARCHAR(12) NOT NULL DEFAULT 'open',
  `due_date` DATE, `source` VARCHAR(30) NOT NULL DEFAULT 'manual', `created_by` INT UNSIGNED DEFAULT NULL, $NOW, `done_at` DATETIME DEFAULT NULL, INDEX(`status`,`assigned_to`)");

// ---- Agentic AI layer -------------------------------------------------------
add_col($pdo, 'users', 'ai_autonomy', "VARCHAR(10) NOT NULL DEFAULT 'ask'");
$T('ai_conversations', "$ID, `user_id` INT UNSIGNED NOT NULL, `title` VARCHAR(120) NOT NULL, `pinned` TINYINT(1) NOT NULL DEFAULT 0, `deleted_at` DATETIME DEFAULT NULL, $NOW,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(`user_id`,`updated_at`)");
$T('ai_messages', "$ID, `conversation_id` INT UNSIGNED NOT NULL, `role` VARCHAR(10) NOT NULL, `content` MEDIUMTEXT NOT NULL, `meta` MEDIUMTEXT, $NOW, INDEX(`conversation_id`),
  FOREIGN KEY (`conversation_id`) REFERENCES `ai_conversations`(`id`) ON DELETE CASCADE");
$T('ai_actions', "$ID, `user_id` INT UNSIGNED DEFAULT NULL, `conversation_id` INT UNSIGNED DEFAULT NULL, `branch_id` INT UNSIGNED DEFAULT NULL, `agent` VARCHAR(24) NOT NULL, `tool` VARCHAR(60) NOT NULL,
  `title` VARCHAR(190) NOT NULL, `preview` TEXT, `args` TEXT NOT NULL, `risk` VARCHAR(8) NOT NULL DEFAULT 'medium', `status` VARCHAR(12) NOT NULL DEFAULT 'proposed', `result` TEXT, `undo` TEXT,
  `dedupe_key` VARCHAR(120) DEFAULT NULL, $NOW, `decided_at` DATETIME DEFAULT NULL, `decided_by` INT UNSIGNED DEFAULT NULL, INDEX(`status`), INDEX(`user_id`), INDEX(`conversation_id`), INDEX(`dedupe_key`)");
$T('ai_insights', "$ID, `agent` VARCHAR(24) NOT NULL, `kind` VARCHAR(12) NOT NULL DEFAULT 'issue', `severity` VARCHAR(8) NOT NULL DEFAULT 'medium', `title` VARCHAR(190) NOT NULL, `detail` TEXT, `prompt` VARCHAR(255),
  `link` VARCHAR(190), `permission` VARCHAR(40) NOT NULL DEFAULT 'dashboard.view', `branch_id` INT UNSIGNED DEFAULT NULL, `status` VARCHAR(12) NOT NULL DEFAULT 'open', `assigned_to` INT UNSIGNED DEFAULT NULL,
  `dedupe_key` VARCHAR(120) NOT NULL UNIQUE, $NOW, `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(`status`,`severity`)");
$T('ai_agent_runs', "$ID, `agent` VARCHAR(24) NOT NULL, `found` INT NOT NULL DEFAULT 0, `proposed` INT NOT NULL DEFAULT 0, `error` VARCHAR(255), `duration_ms` INT NOT NULL DEFAULT 0, $NOW, INDEX(`agent`,`created_at`)");
$T('ai_memory', "$ID, `user_id` INT UNSIGNED NOT NULL, `kind` VARCHAR(8) NOT NULL, `content` VARCHAR(900) NOT NULL, $NOW, INDEX(`user_id`,`kind`)");

// ---- Forecasts (recomputed daily by includes/forecast) -----------------------
$T('forecasts', "`skey` VARCHAR(24) PRIMARY KEY, `daily` MEDIUMTEXT NOT NULL, `sigma` DOUBLE NOT NULL, `model` VARCHAR(80) NOT NULL, `shares` TEXT, `wape` DECIMAL(7,1) DEFAULT NULL, `base_wape` DECIMAL(7,1) DEFAULT NULL");
$pdo->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('service_level', '95'), ('price_elasticity', '1.8'), ('holding_cost_pct', '2')");

// ---- Chart of accounts --------------------------------------------------------
$acc = $pdo->prepare('INSERT IGNORE INTO accounts (code, name, type, is_system) VALUES (?,?,?,1)');
foreach ([['1000','Cash in hand','asset'],['1010','Bank','asset'],['1100','Accounts receivable','asset'],['1200','Inventory','asset'],['1500','Fixed assets','asset'],['1590','Accumulated depreciation','asset'],
    ['2000','Accounts payable','liability'],['2100','Tax payable','liability'],['2200','Payroll liabilities (EPF/ETF)','liability'],['2300','Exchange credits','liability'],['2400','Loyalty redemptions','liability'],
    ['3000','Owner equity','equity'],['4000','Sales revenue','income'],['4100','Sales returns','income'],['4200','Delivery income','income'],
    ['5000','Cost of goods sold','expense'],['5100','Inventory losses and gains','expense'],['6000','Operating expenses','expense'],['6100','Salaries and wages','expense'],['6200','Depreciation','expense'],['6900','Cash over and short','expense']] as $a) $acc->execute($a);

$ins = $pdo->prepare('INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?, ?)');
foreach (['loyalty_enabled' => '1', 'loyalty_spend_per_point' => '1000', 'loyalty_point_value' => '10', 'min_margin_pct' => '15', 'delivery_fee' => '750', 'requisition_prefix' => 'PR', 'order_prefix' => 'ORD',
    'ticket_prefix' => 'TKT', 'ai_autonomy_max' => 'trusted', 'ai_auto_replenish' => '1', 'purchase_budget_monthly' => '25000000'] as $k => $v) $ins->execute([$k, $v]);
