-- CLEANUP-1: remove the employee, new-joiner, salary-notice and employee
-- document modules AND their data (owner decision 2026-12-04, docs/PLAN.md
-- §5). A full backup was taken before this ran. The CREATE migrations
-- (000014-000016, 000021-000028) stay as history; this one undoes them.
--
-- Order matters, because of foreign keys:
--   0. Refuse to start if an employee login is referenced by a kept table
--      through a foreign key that neither cascades nor sets NULL. Employees
--      never had access to the books, so none should exist; if one does,
--      this stops with an error BEFORE anything is dropped or deleted,
--      rather than half-way through.
--   1. Drop the module tables, children first: payroll_run_lines references
--      payroll_runs, users, transactions and accounts; the rest reference
--      users and branches. Nothing outside these tables references them.
--      The salary expenses that "Mark as paid" posted are ordinary rows in
--      transactions (category Salaries) and stay: only the line that linked
--      to them goes, so they become ordinary, voidable expenses.
--   2. Delete users with role 'employee'. What else references users.id:
--        remember_tokens, auth_tokens          ON DELETE CASCADE (go with them)
--        settings, partners, partner_shares, accounts, customers, budgets,
--        profit_distributions, recurring_occurrences.reviewed_by,
--        transactions.voided_by/modified_by,
--        receivables_payables.settled_by/cancelled_by/modified_by
--                                              ON DELETE SET NULL
--        transactions.created_by, attachments.uploaded_by,
--        recurring_rules.created_by, receivables_payables.created_by,
--        ai_usage_log.user_id                  no action: checked in step 0
--        audit_log.user_id                     no foreign key: rows are kept
--                                              as history, unlinked
--   3. Remove 'employee' from users.role, only once no row holds it.
--
-- Files on disk (storage/documents/employee-documents and
-- storage/documents/payroll-screenshots) are NOT touched here; they are
-- removed separately on the host. storage/documents/attachments belongs to
-- transaction attachments and must stay.
--
-- Safe to re-run on MySQL 8 and MariaDB 10.6+: DROP TABLE IF EXISTS, a
-- DELETE that finds nothing the second time, and an information_schema guard
-- on the ENUM change, run through PREPARE like 000021 does.

-- 0. Refuse to start if deleting the employee logins would orphan kept rows.

SET @blocking := (
    SELECT COUNT(*) FROM users u
     WHERE u.role = 'employee'
       AND (EXISTS (SELECT 1 FROM transactions t WHERE t.created_by = u.id)
         OR EXISTS (SELECT 1 FROM attachments a WHERE a.uploaded_by = u.id)
         OR EXISTS (SELECT 1 FROM recurring_rules r WHERE r.created_by = u.id)
         OR EXISTS (SELECT 1 FROM receivables_payables rp WHERE rp.created_by = u.id)
         OR EXISTS (SELECT 1 FROM ai_usage_log l WHERE l.user_id = u.id))
);
-- No SIGNAL outside a stored program, so stop by selecting from a table that
-- does not exist; its name is the message.
SET @ddl := IF(
    @blocking > 0,
    'SELECT 1 FROM cleanup_1_stopped_an_employee_login_owns_financial_records',
    'DO 0'
);
PREPARE ddl FROM @ddl;
EXECUTE ddl;
DEALLOCATE PREPARE ddl;

-- 1. Module tables, children first. -----------------------------------------

DROP TABLE IF EXISTS payroll_run_lines;
DROP TABLE IF EXISTS payroll_runs;
DROP TABLE IF EXISTS joiner_submissions;
DROP TABLE IF EXISTS employee_join_links;
DROP TABLE IF EXISTS employee_documents;
DROP TABLE IF EXISTS employee_salaries;
DROP TABLE IF EXISTS employee_profiles;

-- 2. Employee logins (remember-me and auth tokens cascade with them). -------

DELETE FROM users WHERE role = 'employee';

-- 3. The role itself. --------------------------------------------------------

SET @ddl := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        AND COLUMN_NAME = 'role' AND COLUMN_TYPE LIKE '%''employee''%') = 1,
    'ALTER TABLE users MODIFY COLUMN role ENUM(''admin'',''partner'',''accountant'',''data_entry'',''super_admin'') NOT NULL DEFAULT ''partner''',
    'DO 0'
);
PREPARE ddl FROM @ddl;
EXECUTE ddl;
DEALLOCATE PREPARE ddl;
