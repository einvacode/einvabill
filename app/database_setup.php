<?php
/**
 * Database Setup & Migration Script
 * This script handles all table creation, seed data, and schema migrations.
 * It should only be called when dev/admin wants to update the schema
 * or when the application detects a version mismatch.
 */

function run_database_setup($db) {
    // 1. Create Tables
    $db->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT UNIQUE NOT NULL,
            password TEXT NOT NULL,
            role TEXT NOT NULL,
            name TEXT NOT NULL,
            area TEXT,
            customer_id INTEGER,
            brand_name TEXT,
            brand_logo TEXT,
            brand_qris TEXT,
            brand_address TEXT,
            brand_contact TEXT,
            brand_bank TEXT,
            brand_rekening TEXT,
            wa_template TEXT,
            wa_template_paid TEXT
        );

        CREATE TABLE IF NOT EXISTS customers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_code TEXT,
            name TEXT NOT NULL,
            address TEXT,
            contact TEXT,
            package_name TEXT,
            monthly_fee REAL,
            ip_address TEXT,
            type TEXT DEFAULT 'customer',
            registration_date TEXT,
            billing_date INTEGER,
            router_id INTEGER DEFAULT 0,
            pppoe_name TEXT,
            area TEXT,
            created_by INTEGER DEFAULT 0,
            lat TEXT,
            lng TEXT,
            odp_id INTEGER DEFAULT 0,
            odp_port INTEGER,
            path_json TEXT,
            ppn_active INTEGER DEFAULT 0,
            bhp_active INTEGER DEFAULT 0,
            uso_active INTEGER DEFAULT 0,
            bhp_rate REAL DEFAULT 0.5,
            uso_rate REAL DEFAULT 1.25,
            omset_basis TEXT DEFAULT 'billed',
            pks_number TEXT,
            pks_start_date TEXT,
            pks_end_date TEXT
        );

        CREATE TABLE IF NOT EXISTS invoices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            customer_id INTEGER NOT NULL,
            amount REAL NOT NULL,
            due_date TEXT NOT NULL,
            status TEXT DEFAULT 'Belum Lunas',
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            discount REAL DEFAULT 0,
            FOREIGN KEY(customer_id) REFERENCES customers(id)
        );

        CREATE TABLE IF NOT EXISTS payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            invoice_id INTEGER NOT NULL,
            amount REAL NOT NULL,
            payment_date TEXT DEFAULT CURRENT_TIMESTAMP,
            received_by INTEGER,
            FOREIGN KEY(invoice_id) REFERENCES invoices(id),
            FOREIGN KEY(received_by) REFERENCES users(id)
        );

        CREATE TABLE IF NOT EXISTS settings (
            id INTEGER PRIMARY KEY DEFAULT 1,
            company_name TEXT NOT NULL,
            company_tagline TEXT,
            company_contact TEXT,
            company_address TEXT,
            company_logo TEXT,
            wa_template TEXT,
            wa_template_paid TEXT,
            bank_account TEXT,
            router_ip TEXT,
            router_user TEXT,
            router_pass TEXT,
            router_port INTEGER,
            site_url TEXT DEFAULT 'http://fibernodeinternet.com',
            license_key TEXT,
            license_expiry TEXT,
            license_type TEXT,
            installation_date TEXT,
            acs_url TEXT,
            acs_user TEXT,
            acs_pass TEXT,
            landing_hero_title TEXT,
            landing_hero_text TEXT,
            landing_about_us TEXT,
            db_version INTEGER DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS routers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            host TEXT NOT NULL,
            port INTEGER DEFAULT 8728,
            username TEXT NOT NULL,
            password TEXT NOT NULL,
            created_by INTEGER DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS invoice_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            invoice_id INTEGER NOT NULL,
            description TEXT NOT NULL,
            qty INTEGER DEFAULT 1,
            unit_price REAL DEFAULT 0,
            amount REAL NOT NULL,
            FOREIGN KEY(invoice_id) REFERENCES invoices(id)
        );

        CREATE TABLE IF NOT EXISTS landing_packages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            speed TEXT NOT NULL,
            price INTEGER NOT NULL DEFAULT 0,
            description TEXT,
            features TEXT,
            is_active INTEGER NOT NULL DEFAULT 1,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS landing_logos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            image_path TEXT,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS infrastructure_assets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            type TEXT NOT NULL,
            parent_id INTEGER DEFAULT 0,
            lat TEXT,
            lng TEXT,
            total_ports INTEGER DEFAULT 8,
            brand TEXT,
            description TEXT,
            price REAL DEFAULT 0,
            status TEXT DEFAULT 'Deployed',
            installation_date TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            created_by INTEGER DEFAULT 0,
            path_json TEXT
        );

        CREATE TABLE IF NOT EXISTS banners (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title TEXT NOT NULL,
            content TEXT,
            image_path TEXT,
            target_role TEXT DEFAULT 'all',
            is_active INTEGER DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS packages (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            fee REAL NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            created_by INTEGER DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS areas (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS expenses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category TEXT NOT NULL,
            amount REAL NOT NULL,
            description TEXT,
            date TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            created_by INTEGER DEFAULT 0
        );

        CREATE TABLE IF NOT EXISTS auto_invoice_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            report_json TEXT NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(tenant_id) REFERENCES settings(id)
        );

        CREATE TABLE IF NOT EXISTS wa_message_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            invoice_id INTEGER NOT NULL,
            customer_id INTEGER NOT NULL,
            customer_name TEXT,
            phone_number TEXT,
            message_type TEXT DEFAULT 'reminder',
            status TEXT DEFAULT 'sent',
            sent_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            sent_by INTEGER,
            notes TEXT,
            tenant_id INTEGER DEFAULT 1,
            FOREIGN KEY(invoice_id) REFERENCES invoices(id),
            FOREIGN KEY(customer_id) REFERENCES customers(id),
            FOREIGN KEY(sent_by) REFERENCES users(id)
        );

        CREATE TABLE IF NOT EXISTS invoice_item_catalog (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            description TEXT NOT NULL,
            unit_price REAL DEFAULT 0,
            created_at TEXT
        );

        CREATE TABLE IF NOT EXISTS expense_categories (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            name TEXT NOT NULL,
            description TEXT,
            sort_order INTEGER DEFAULT 0,
            created_at TEXT
        );

        CREATE TABLE IF NOT EXISTS cash_accounts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            name TEXT NOT NULL,
            type TEXT DEFAULT 'cash',
            owner_user_id INTEGER,
            account_number TEXT,
            opening_balance REAL DEFAULT 0,
            opening_date TEXT,
            is_default INTEGER DEFAULT 0,
            is_active INTEGER DEFAULT 1,
            created_at TEXT
        );

        CREATE TABLE IF NOT EXISTS cash_transfers (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            type TEXT DEFAULT 'transfer',
            from_account_id INTEGER,
            to_account_id INTEGER,
            amount REAL NOT NULL,
            date TEXT NOT NULL,
            note TEXT,
            created_by INTEGER,
            created_at TEXT
        );

        CREATE TABLE IF NOT EXISTS recurring_expenses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            name TEXT NOT NULL,
            category TEXT NOT NULL,
            amount REAL NOT NULL,
            account_id INTEGER,
            day_of_month INTEGER DEFAULT 1,
            start_date TEXT NOT NULL,
            end_date TEXT,
            description TEXT,
            is_active INTEGER DEFAULT 1,
            created_at TEXT
        );

        CREATE TABLE IF NOT EXISTS audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            user_id INTEGER,
            user_name TEXT,
            user_role TEXT,
            action TEXT NOT NULL,
            entity TEXT,
            entity_id TEXT,
            summary TEXT,
            meta_json TEXT,
            ip TEXT,
            created_at TEXT
        );

        CREATE TABLE IF NOT EXISTS login_attempts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            username TEXT,
            ip TEXT,
            attempted_at DATETIME DEFAULT CURRENT_TIMESTAMP
        );

        CREATE TABLE IF NOT EXISTS hrd_settings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER UNIQUE NOT NULL,
            work_start TEXT DEFAULT '08:00',
            work_end TEXT DEFAULT '17:00',
            late_tolerance_minutes INTEGER DEFAULT 15,
            require_face_photo INTEGER DEFAULT 1,
            require_gps INTEGER DEFAULT 0,
            office_lat TEXT,
            office_lng TEXT,
            office_radius_m INTEGER DEFAULT 0,
            work_days TEXT DEFAULT '1,2,3,4,5,6',
            signer_name TEXT,
            signer_title TEXT DEFAULT 'Direktur / Pimpinan',
            allow_field_attendance INTEGER DEFAULT 1,
            updated_at TEXT
        );

        CREATE TABLE IF NOT EXISTS hrd_attendances (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            user_id INTEGER NOT NULL,
            work_date TEXT NOT NULL,
            clock_in_at TEXT,
            clock_in_photo TEXT,
            clock_in_lat TEXT,
            clock_in_lng TEXT,
            clock_in_accuracy REAL,
            clock_in_distance_m REAL,
            clock_in_note TEXT,
            clock_out_at TEXT,
            clock_out_photo TEXT,
            clock_out_lat TEXT,
            clock_out_lng TEXT,
            clock_out_note TEXT,
            status TEXT DEFAULT 'Hadir',
            late_minutes INTEGER DEFAULT 0,
            work_minutes INTEGER DEFAULT 0,
            is_field_duty INTEGER DEFAULT 0,
            field_location TEXT,
            field_verify_status TEXT DEFAULT '',
            field_verified_by INTEGER,
            field_verified_at TEXT,
            field_verify_note TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(tenant_id, user_id, work_date),
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
        );

        CREATE TABLE IF NOT EXISTS hrd_contracts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            user_id INTEGER,
            contract_number TEXT NOT NULL,
            contract_type TEXT NOT NULL,
            employee_name TEXT NOT NULL,
            employee_nik TEXT,
            employee_birth_place TEXT,
            employee_birth_date TEXT,
            employee_gender TEXT DEFAULT 'Laki-laki',
            employee_address TEXT,
            employee_phone TEXT,
            job_title TEXT NOT NULL,
            department TEXT,
            work_location TEXT,
            start_date TEXT NOT NULL,
            end_date TEXT,
            duration_months INTEGER DEFAULT 0,
            probation_months INTEGER DEFAULT 0,
            base_salary REAL DEFAULT 0,
            allowances REAL DEFAULT 0,
            allowance_detail TEXT,
            work_hours TEXT DEFAULT 'Senin - Sabtu, 08:00 - 17:00 WIB (40 jam/minggu sesuai PP 35/2021)',
            job_scope TEXT,
            bpjs_kesehatan INTEGER DEFAULT 1,
            bpjs_ketenagakerjaan INTEGER DEFAULT 1,
            pkwt_compensation_note TEXT,
            custom_clauses TEXT,
            signer_name TEXT,
            signer_title TEXT,
            signed_place TEXT,
            signed_date TEXT,
            status TEXT DEFAULT 'Aktif',
            created_by INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
        );

        CREATE TABLE IF NOT EXISTS hrd_reimbursements (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            user_id INTEGER NOT NULL,
            expense_date TEXT NOT NULL,
            category TEXT NOT NULL,
            amount REAL NOT NULL,
            description TEXT NOT NULL,
            receipt_path TEXT,
            status TEXT DEFAULT 'Menunggu',
            reviewed_by INTEGER,
            reviewed_at TEXT,
            reject_reason TEXT,
            paid_by INTEGER,
            paid_at TEXT,
            payment_account_id INTEGER,
            payment_proof_path TEXT,
            expense_id INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
        );

        CREATE TABLE IF NOT EXISTS hrd_leave_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            user_id INTEGER NOT NULL,
            leave_type TEXT NOT NULL,
            start_date TEXT NOT NULL,
            end_date TEXT NOT NULL,
            total_days INTEGER NOT NULL DEFAULT 1,
            reason TEXT NOT NULL,
            status TEXT DEFAULT 'Menunggu',
            reviewed_by INTEGER,
            reviewed_at TEXT,
            reject_reason TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
        );

        CREATE TABLE IF NOT EXISTS hrd_contract_jobdesks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            role_key TEXT,
            name TEXT NOT NULL,
            job_title TEXT NOT NULL,
            department TEXT,
            work_days_system INTEGER DEFAULT 6,
            job_scope TEXT NOT NULL,
            is_active INTEGER DEFAULT 1,
            sort_order INTEGER DEFAULT 0,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT
        );

        CREATE TABLE IF NOT EXISTS hrd_employees (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            user_id INTEGER,
            employee_code TEXT,
            full_name TEXT NOT NULL,
            nik TEXT,
            birth_place TEXT,
            birth_date TEXT,
            gender TEXT DEFAULT 'Laki-laki',
            phone TEXT,
            address TEXT,
            job_title TEXT NOT NULL,
            department TEXT,
            work_location TEXT,
            join_date TEXT,
            employment_status TEXT DEFAULT 'Aktif',
            work_days_system INTEGER DEFAULT 6,
            base_salary REAL DEFAULT 0,
            fixed_allowances REAL DEFAULT 0,
            allowance_detail TEXT,
            meal_allowance_daily REAL DEFAULT 0,
            transport_allowance_daily REAL DEFAULT 0,
            pay_day INTEGER DEFAULT 25,
            bank_name TEXT,
            bank_account TEXT,
            notes TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
        );

        CREATE TABLE IF NOT EXISTS hrd_cash_advances (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            employee_id INTEGER,
            user_id INTEGER,
            employee_name TEXT NOT NULL,
            request_date TEXT NOT NULL,
            amount REAL NOT NULL,
            installment_months INTEGER DEFAULT 1,
            monthly_deduction REAL NOT NULL,
            paid_amount REAL DEFAULT 0,
            remaining_amount REAL NOT NULL,
            reason TEXT NOT NULL,
            status TEXT DEFAULT 'Menunggu',
            disbursed_at TEXT,
            payment_account_id INTEGER,
            expense_id INTEGER,
            approved_by INTEGER,
            approved_at TEXT,
            reject_reason TEXT,
            notes TEXT,
            created_by INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT,
            FOREIGN KEY(employee_id) REFERENCES hrd_employees(id) ON DELETE SET NULL,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
        );

        CREATE TABLE IF NOT EXISTS hrd_cash_advance_repayments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            cash_advance_id INTEGER NOT NULL,
            payment_date TEXT NOT NULL,
            amount REAL NOT NULL,
            method TEXT DEFAULT 'Potong Gaji',
            period_ym TEXT,
            notes TEXT,
            recorded_by INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(cash_advance_id) REFERENCES hrd_cash_advances(id) ON DELETE CASCADE
        );

        CREATE TABLE IF NOT EXISTS hrd_overtimes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            employee_id INTEGER,
            user_id INTEGER,
            employee_name TEXT NOT NULL,
            work_date TEXT NOT NULL,
            day_type TEXT DEFAULT 'weekday',
            work_days_system INTEGER DEFAULT 6,
            start_time TEXT,
            end_time TEXT,
            hours REAL NOT NULL,
            monthly_wage_base REAL DEFAULT 0,
            hourly_rate REAL DEFAULT 0,
            multiplier_points REAL DEFAULT 0,
            overtime_pay REAL DEFAULT 0,
            meal_required INTEGER DEFAULT 0,
            reason TEXT NOT NULL,
            status TEXT DEFAULT 'Menunggu',
            approved_by INTEGER,
            approved_at TEXT,
            reject_reason TEXT,
            notes TEXT,
            created_by INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT,
            FOREIGN KEY(employee_id) REFERENCES hrd_employees(id) ON DELETE SET NULL,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
        );
    ");

    // Partner PKS Contracts (Komdigi Salam T3 Compliance)
    $db->exec("
        CREATE TABLE IF NOT EXISTS partner_pks_contracts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            partner_customer_id INTEGER,
            pks_number TEXT NOT NULL,
            title TEXT,
            status TEXT DEFAULT 'Aktif',
            signed_place TEXT,
            signed_date TEXT,
            start_date TEXT NOT NULL,
            end_date TEXT NOT NULL,
            duration_months INTEGER DEFAULT 12,
            first_party_signer_name TEXT,
            first_party_signer_title TEXT DEFAULT 'Direktur Utama',
            first_party_company_name TEXT,
            first_party_nib TEXT,
            first_party_isp_license TEXT,
            first_party_kbli_licenses TEXT,
            first_party_address TEXT,
            second_party_name TEXT NOT NULL,
            second_party_title TEXT DEFAULT 'Pemilik / Pimpinan Mitra',
            second_party_company TEXT,
            second_party_nik_npwp TEXT,
            second_party_address TEXT,
            second_party_phone TEXT,
            second_party_area TEXT,
            bandwidth_package TEXT,
            bandwidth_capacity TEXT,
            bandwidth_commitment_fee REAL DEFAULT 0,
            bhp_active INTEGER DEFAULT 1,
            bhp_rate REAL DEFAULT 0.5,
            uso_active INTEGER DEFAULT 1,
            uso_rate REAL DEFAULT 1.25,
            omset_basis TEXT DEFAULT 'billed',
            billing_due_day INTEGER DEFAULT 10,
            late_penalty_pct REAL DEFAULT 0,
            sla_uptime_pct REAL DEFAULT 99.0,
            t3_centralized_billing INTEGER DEFAULT 1,
            t3_official_receipt INTEGER DEFAULT 1,
            t3_no_subreseller INTEGER DEFAULT 1,
            bank_account_info TEXT,
            custom_clauses TEXT,
            created_by INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT,
            FOREIGN KEY(partner_customer_id) REFERENCES customers(id) ON DELETE SET NULL
        );
    ");

    // Executive Financial & KPI Tables (CAPEX, OPEX/HPP, CPE/ONT Inventory)
    $db->exec("
        CREATE TABLE IF NOT EXISTS fin_capex_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            item_name TEXT NOT NULL,
            category TEXT NOT NULL,
            area TEXT,
            odp_id INTEGER DEFAULT 0,
            purchase_date TEXT NOT NULL,
            amount REAL NOT NULL DEFAULT 0,
            useful_life_months INTEGER DEFAULT 48,
            salvage_value REAL DEFAULT 0,
            vendor TEXT,
            notes TEXT,
            created_by INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        );
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS fin_opex_entries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            period_ym TEXT NOT NULL,
            entry_date TEXT NOT NULL,
            cost_group TEXT NOT NULL DEFAULT 'FIXED_OPEX',
            category TEXT NOT NULL,
            description TEXT,
            amount REAL NOT NULL DEFAULT 0,
            area TEXT,
            notes TEXT,
            created_by INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP
        );
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS fin_cpe_inventory (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER DEFAULT 1,
            serial_number TEXT,
            model TEXT NOT NULL,
            brand TEXT,
            purchase_date TEXT NOT NULL,
            unit_cost REAL NOT NULL DEFAULT 0,
            install_material_cost REAL DEFAULT 0,
            useful_life_months INTEGER DEFAULT 36,
            status TEXT DEFAULT 'Stok',
            customer_id INTEGER DEFAULT 0,
            area TEXT,
            installed_date TEXT,
            notes TEXT,
            created_by INTEGER,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(customer_id) REFERENCES customers(id) ON DELETE SET NULL
        );
    ");

    // 2. Incremental Schema Migrations (Safety check for existing databases)
    $cols_to_add = [
        'customers' => ['router_id' => 'INTEGER DEFAULT 0', 'pppoe_name' => 'TEXT', 'customer_code' => 'TEXT', 'area' => 'TEXT', 'created_by' => 'INTEGER DEFAULT 0', 'lat' => 'TEXT', 'lng' => 'TEXT', 'odp_id' => 'INTEGER DEFAULT 0', 'odp_port' => 'INTEGER', 'path_json' => 'TEXT', 'collector_id' => 'INTEGER DEFAULT 0', 'tenant_id' => 'INTEGER DEFAULT 1', 'ppn_active' => 'INTEGER DEFAULT 0', 'bhp_active' => 'INTEGER DEFAULT 0', 'uso_active' => 'INTEGER DEFAULT 0', 'bhp_rate' => 'REAL DEFAULT 0.5', 'uso_rate' => 'REAL DEFAULT 1.25', 'omset_basis' => "TEXT DEFAULT 'billed'", 'pks_number' => 'TEXT', 'pks_start_date' => 'TEXT', 'pks_end_date' => 'TEXT', 'email' => 'TEXT', 'company_name' => 'TEXT', 'npwp' => 'TEXT', 'installation_fee' => 'REAL DEFAULT 0', 'service_status' => "TEXT DEFAULT 'Aktif'", 'churn_date' => 'TEXT'],
        'users' => ['area' => 'TEXT', 'customer_id' => 'INTEGER', 'brand_name' => 'TEXT', 'brand_logo' => 'TEXT', 'brand_qris' => 'TEXT', 'brand_address' => 'TEXT', 'brand_contact' => 'TEXT', 'brand_bank' => 'TEXT', 'brand_rekening' => 'TEXT', 'wa_template' => 'TEXT', 'wa_template_paid' => 'TEXT', 'tenant_id' => 'INTEGER DEFAULT 1', 'must_change_password' => 'INTEGER DEFAULT 0'],
        'invoices' => ['discount' => 'REAL DEFAULT 0', 'tenant_id' => 'INTEGER DEFAULT 1', 'billing_address' => 'TEXT', 'billing_phone' => 'TEXT', 'billing_email' => 'TEXT', 'issued_by_id' => 'INTEGER', 'issued_by_name' => 'TEXT', 'payment_instructions' => 'TEXT', 'created_via' => 'TEXT', 'billing_company' => 'TEXT', 'billing_npwp' => 'TEXT'],
        'routers' => ['created_by' => 'INTEGER DEFAULT 0', 'tenant_id' => 'INTEGER DEFAULT 1', 'api_type' => "TEXT DEFAULT 'api'", 'verify_ssl' => 'INTEGER DEFAULT 0'],
        'packages' => ['created_by' => 'INTEGER DEFAULT 0', 'tenant_id' => 'INTEGER DEFAULT 1'],
        'expenses' => ['created_by' => 'INTEGER DEFAULT 0', 'tenant_id' => 'INTEGER DEFAULT 1', 'receipt_path' => 'TEXT', 'account_id' => 'INTEGER', 'recurring_id' => 'INTEGER'],
        'infrastructure_assets' => ['price' => 'REAL DEFAULT 0', 'status' => "TEXT DEFAULT 'Deployed'", 'installation_date' => 'TEXT', 'created_by' => 'INTEGER DEFAULT 0', 'path_json' => 'TEXT', 'tenant_id' => 'INTEGER DEFAULT 1'],
        'payments' => ['tenant_id' => 'INTEGER DEFAULT 1', 'account_id' => 'INTEGER'],
        'invoice_items' => ['qty' => 'INTEGER DEFAULT 1', 'unit_price' => 'REAL DEFAULT 0'],
        'areas' => ['tenant_id' => 'INTEGER DEFAULT 1'],
        'banners' => ['tenant_id' => 'INTEGER DEFAULT 1'],
        'landing_packages' => ['tenant_id' => 'INTEGER DEFAULT 1'],
        'landing_logos' => ['tenant_id' => 'INTEGER DEFAULT 1'],
        'hrd_settings' => ['default_weekly_off' => 'INTEGER DEFAULT 1', 'default_annual_leave' => 'INTEGER DEFAULT 12', 'allow_field_attendance' => 'INTEGER DEFAULT 1'],
        'hrd_attendances' => ['is_field_duty' => 'INTEGER DEFAULT 0', 'field_location' => 'TEXT', 'field_verify_status' => "TEXT DEFAULT ''", 'field_verified_by' => 'INTEGER', 'field_verified_at' => 'TEXT', 'field_verify_note' => 'TEXT'],
        'hrd_contracts' => [
            'wage_items_json' => 'TEXT',
            'weekly_off_days' => 'INTEGER DEFAULT 1',
            'annual_leave_days' => 'INTEGER DEFAULT 12',
            'pkwt_basis' => "TEXT DEFAULT 'duration'",
            'pkwt_project_name' => 'TEXT',
            'jobdesk_id' => 'INTEGER',
            'business_field' => 'TEXT',
            'work_days_system' => 'INTEGER DEFAULT 6',
            'meal_allowance_daily' => 'REAL DEFAULT 0',
            'transport_allowance_daily' => 'REAL DEFAULT 0',
            'pay_day' => 'INTEGER DEFAULT 25',
            'late_tolerance_minutes' => 'INTEGER DEFAULT 15',
            'late_penalty_amount' => 'REAL DEFAULT 15000',
            'late_cut_meal' => 'INTEGER DEFAULT 1',
            'nda_years' => 'INTEGER DEFAULT 3',
            'overtime_eligible' => 'INTEGER DEFAULT 1',
        ],
        'settings' => ['license_key' => 'TEXT', 'license_expiry' => 'TEXT', 'license_type' => 'TEXT', 'installation_date' => 'TEXT', 'site_url' => "TEXT DEFAULT 'http://fibernodeinternet.com'", 'acs_url' => 'TEXT', 'acs_user' => 'TEXT', 'acs_pass' => 'TEXT', 'landing_hero_title' => 'TEXT', 'landing_hero_text' => 'TEXT', 'landing_about_us' => 'TEXT', 'db_version' => 'INTEGER DEFAULT 0', 'tenant_id' => 'INTEGER DEFAULT 1', 'debug_mode' => 'INTEGER DEFAULT 0', 'company_qris' => 'TEXT', 'company_contact' => 'TEXT', 'fin_opening_date' => 'TEXT', 'fin_opening_cash' => 'REAL DEFAULT 0', 'fin_paid_capital' => 'REAL DEFAULT 0', 'fin_liabilities' => 'REAL DEFAULT 0', 'fin_asset_life_years' => 'INTEGER DEFAULT 4', 'fin_tax_rate' => 'REAL DEFAULT 0.5', 'auto_invoice_enabled' => 'INTEGER DEFAULT 1', 'auto_invoice_lead_days' => 'INTEGER DEFAULT 3', 'isp_license_number' => 'TEXT', 'kbli_61101_license' => 'TEXT', 'kbli_61102_license' => 'TEXT', 'kbli_61104_license' => 'TEXT', 't3_official_receipt' => 'INTEGER DEFAULT 1', 't3_use_isp_bank' => 'INTEGER DEFAULT 0', 'exec_extra_capex' => 'REAL DEFAULT 0', 'exec_fixed_cost_override' => 'REAL DEFAULT 0', 'exec_variable_cost_pct' => 'REAL DEFAULT 0', 'exec_profit_target' => 'REAL DEFAULT 0']
    ];

    foreach ($cols_to_add as $table => $cols) {
        foreach ($cols as $col => $def) {
            try { $db->exec("ALTER TABLE $table ADD COLUMN $col $def"); } catch (Exception $e) {}
        }
    }

    // Repair: before v25, init.php selected settings.debug_mode, which no
    // migration ever created. The failed SELECT made init.php believe the
    // tenant had no settings row and insert a fresh "Perusahaan Baru" row
    // on every request. Keep the oldest row per tenant, drop the rest.
    try {
        $db->exec("DELETE FROM settings WHERE company_name = 'Perusahaan Baru'
                   AND id NOT IN (SELECT MIN(id) FROM settings GROUP BY tenant_id)");
    } catch (Exception $e) {}

    // Seed the saved-item catalog from line items already used on invoices
    // (one row per description per tenant); idempotent.
    try {
        $db->exec("INSERT INTO invoice_item_catalog (tenant_id, description, unit_price, created_at)
                   SELECT i.tenant_id, TRIM(ii.description),
                          MAX(CASE WHEN ii.unit_price > 0 THEN ii.unit_price
                                   WHEN ii.qty > 0 THEN ROUND(ii.amount / ii.qty) ELSE ii.amount END),
                          datetime('now')
                   FROM invoice_items ii JOIN invoices i ON i.id = ii.invoice_id
                   WHERE ii.description IS NOT NULL AND TRIM(ii.description) <> ''
                     AND NOT EXISTS (SELECT 1 FROM invoice_item_catalog c
                                     WHERE c.tenant_id = i.tenant_id AND LOWER(c.description) = LOWER(TRIM(ii.description)))
                   GROUP BY i.tenant_id, LOWER(TRIM(ii.description))");
    } catch (Exception $e) {}

    // 3. Performance Indexes
    $db->exec("CREATE INDEX IF NOT EXISTS idx_invoices_customer ON invoices(customer_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_invoices_status ON invoices(status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_invoices_due ON invoices(due_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_payments_invoice ON payments(invoice_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_type ON customers(type)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_area ON customers(area)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_code ON customers(customer_code)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_reg_date ON customers(registration_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_payments_date ON payments(payment_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_created_by ON customers(created_by)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_collector ON customers(collector_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_expenses_date ON expenses(date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_audit_tenant_date ON audit_logs(tenant_id, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_tenant ON customers(tenant_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_users_tenant ON users(tenant_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_invoices_tenant_status_due ON invoices(tenant_id, status, due_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_tenant_collector ON customers(tenant_id, collector_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_tenant_created ON customers(tenant_id, created_by)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_payments_tenant_date ON payments(tenant_id, payment_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_settings_tenant ON settings(tenant_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_tenant_type ON customers(tenant_id, type)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_tenant_name ON customers(tenant_id, name)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_tenant_code ON customers(tenant_id, customer_code)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_tenant_regdate ON customers(tenant_id, registration_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_customers_tenant_billdate ON customers(tenant_id, billing_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_invoices_tenant_customer_due ON invoices(tenant_id, customer_id, due_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_invoices_tenant_customer_status ON invoices(tenant_id, customer_id, status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_payments_tenant_invoice_date ON payments(tenant_id, invoice_id, payment_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_users_tenant_role ON users(tenant_id, role)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_invoice_items_invoice ON invoice_items(invoice_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_wa_message_logs_invoice ON wa_message_logs(invoice_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_wa_message_logs_customer ON wa_message_logs(customer_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_wa_message_logs_tenant_sent ON wa_message_logs(tenant_id, sent_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_wa_message_logs_status ON wa_message_logs(status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_login_attempts_time ON login_attempts(attempted_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_att_tenant_date ON hrd_attendances(tenant_id, work_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_att_user_date ON hrd_attendances(user_id, work_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_att_field_verify ON hrd_attendances(tenant_id, is_field_duty, field_verify_status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_contracts_tenant_user ON hrd_contracts(tenant_id, user_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_reimb_tenant_status ON hrd_reimbursements(tenant_id, status, expense_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_reimb_user ON hrd_reimbursements(user_id, created_at)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_leave_tenant_status ON hrd_leave_requests(tenant_id, status, start_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_leave_user ON hrd_leave_requests(user_id, start_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_emp_tenant_status ON hrd_employees(tenant_id, employment_status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_emp_tenant_user ON hrd_employees(tenant_id, user_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_ca_tenant_status ON hrd_cash_advances(tenant_id, status, request_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_ca_emp ON hrd_cash_advances(employee_id, status)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_carep_ca ON hrd_cash_advance_repayments(cash_advance_id, payment_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_ot_tenant_status ON hrd_overtimes(tenant_id, status, work_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_hrd_ot_emp_date ON hrd_overtimes(employee_id, work_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_partner_pks_tenant_partner ON partner_pks_contracts(tenant_id, partner_customer_id)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_partner_pks_tenant_status ON partner_pks_contracts(tenant_id, status, end_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_capex_tenant_area ON fin_capex_items(tenant_id, area, purchase_date)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_opex_tenant_ym ON fin_opex_entries(tenant_id, period_ym, cost_group)");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_fin_cpe_tenant_status ON fin_cpe_inventory(tenant_id, status, customer_id)");

    // 4. Seed Data
    // Default Settings
    $prev_db_ver = 0;
    try { $prev_db_ver = (int)$db->query("SELECT db_version FROM settings WHERE id=1")->fetchColumn(); } catch (Exception $e) {}

    // v40: Partner BHP/USO defaults to 'billed' (paid + unpaid invoices, regardless of customer payment status)
    if ($prev_db_ver < 40) {
        try {
            $db->exec("UPDATE customers SET omset_basis = 'billed' WHERE type = 'partner' AND (omset_basis IS NULL OR omset_basis = '' OR omset_basis = 'paid')");
        } catch (Exception $e) {}
    }

    $check_settings = $db->query("SELECT COUNT(*) FROM settings")->fetchColumn();
    if ($check_settings == 0) {
        $db->exec("INSERT INTO settings (id, company_name, company_tagline, company_address, wa_template, landing_hero_title, landing_hero_text, db_version) 
                  VALUES (1, 'EinvaBill ISP', 'Internet Cepat & Layanan Prima', 'Alamat Perusahaan Anda', 'Halo {nama}, tagihan Anda sebesar {tagihan} sudah terbit.', 'Koneksi Super Cepat & Stabil', 'Solusi internet dan IT untuk kebutuhan personal dan korporasi.', 49)");
    } else {
        $db->exec("UPDATE settings SET db_version = 49 WHERE id = 1");
    }

    // Default Users
    $check_users = $db->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($check_users == 0) {
        $hash = password_hash('123456', PASSWORD_DEFAULT);
        // Seeded accounts must set their own password on first login.
        $stmt = $db->prepare("INSERT INTO users (username, password, role, name, must_change_password) VALUES (?, ?, ?, ?, 1)");
        $stmt->execute(['admin', $hash, 'admin', 'Administrator']);
        $stmt->execute(['tagih', $hash, 'collector', 'Petugas Tagih']);
        $stmt->execute(['mitra', $hash, 'partner', 'Mitra Partner']);
    }

    // Landing Packages
    $check_landing = $db->query("SELECT COUNT(*) FROM landing_packages")->fetchColumn();
    if ($check_landing == 0) {
        $stmt_pkg = $db->prepare("INSERT INTO landing_packages (name, speed, price, features, sort_order) VALUES (?, ?, ?, ?, ?)");
        $stmt_pkg->execute(['Paket Basic', '10 Mbps', 150000, 'Koneksi Stabil, Uptime 99%, Dukungan 24/7', 1]);
        $stmt_pkg->execute(['Paket Family', '20 Mbps', 250000, 'Koneksi Cepat, Gratis Router WiFi, Dukungan 24/7', 2]);
        $stmt_pkg->execute(['Paket Pro', '50 Mbps', 450000, 'High Speed Fiber, Prioritas Traffic, Dukungan VVIP', 3]);
    }

    // 5. Cleanup / Normalization tasks (Only run during setup)
    // Area normalization
    try {
        $existing_areas = $db->query("SELECT DISTINCT area FROM customers WHERE area IS NOT NULL AND area != ''")->fetchAll(PDO::FETCH_COLUMN);
        $stmt_ins = $db->prepare("INSERT OR IGNORE INTO areas (name) VALUES (?)");
        foreach($existing_areas as $a_name) { $stmt_ins->execute([trim($a_name)]); }
    } catch(Exception $e) {}

    // Customer Code generation
    $nocode = $db->query("SELECT id FROM customers WHERE customer_code IS NULL OR customer_code = ''")->fetchAll();
    if (count($nocode) > 0) {
        $stmt_code = $db->prepare("UPDATE customers SET customer_code = ? WHERE id = ?");
        $stmt_check = $db->prepare("SELECT COUNT(*) FROM customers WHERE customer_code = ?");
        foreach ($nocode as $nc) {
            do {
                $code = 'CUST-' . str_pad(mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
                $stmt_check->execute([$code]);
                $exists = (int)$stmt_check->fetchColumn();
                $stmt_check->closeCursor();
            } while ($exists > 0);
            $stmt_code->execute([$code, $nc['id']]);
            $stmt_code->closeCursor();
        }
        unset($stmt_code, $stmt_check);
    }

    // Performance housekeeping
    try { $db->exec("ANALYZE;"); } catch (Exception $e) {}
    try { $db->exec("VACUUM;"); } catch (Exception $e) {}
}
