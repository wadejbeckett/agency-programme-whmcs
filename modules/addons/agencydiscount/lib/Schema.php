<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace AgencyDiscount;

/** DDL for the module's tables (MySQL/MariaDB dialect). */
final class Schema
{
    public const TABLES = ['mod_agencydiscount_clients', 'mod_agencydiscount_log', 'mod_agencydiscount_invoices', 'mod_agencydiscount_free_plans'];

    private const CLIENTS = <<<'SQL'
CREATE TABLE IF NOT EXISTS mod_agencydiscount_clients (
  client_id INT NOT NULL PRIMARY KEY,
  approved TINYINT(1) NOT NULL DEFAULT 0,
  note VARCHAR(255) NOT NULL DEFAULT '',
  approved_by VARCHAR(64) NOT NULL DEFAULT '',
  approved_at DATETIME NULL,
  effective_from DATE NULL,
  currency VARCHAR(3) NOT NULL DEFAULT '',
  spend DECIMAL(16,2) NOT NULL DEFAULT 0.00,
  tier_index INT NULL,
  tier_percent DECIMAL(5,2) NULL,
  counted_services INT NOT NULL DEFAULT 0,
  counted_addons INT NOT NULL DEFAULT 0,
  calculated_at DATETIME NULL,
  updated_at DATETIME NOT NULL
) DEFAULT CHARSET=utf8mb4
SQL;

    private const LOG = <<<'SQL'
CREATE TABLE IF NOT EXISTS mod_agencydiscount_log (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  client_id INT NULL,
  invoice_id INT NULL,
  event VARCHAR(32) NOT NULL,
  detail TEXT NOT NULL,
  actor VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY idx_client (client_id),
  KEY idx_created (created_at)
) DEFAULT CHARSET=utf8mb4
SQL;

    private const INVOICES = <<<'SQL'
CREATE TABLE IF NOT EXISTS mod_agencydiscount_invoices (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  invoice_id INT NOT NULL,
  line TINYINT NOT NULL DEFAULT 0,
  client_id INT NOT NULL,
  item_id INT NULL,
  taxed TINYINT(1) NOT NULL DEFAULT 0,
  tier_index INT NOT NULL,
  percent DECIMAL(5,2) NOT NULL,
  base DECIMAL(16,2) NOT NULL,
  amount DECIMAL(16,2) NOT NULL,
  dry_run TINYINT(1) NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY idx_invoice_line (invoice_id, line),
  KEY idx_client (client_id)
) DEFAULT CHARSET=utf8mb4
SQL;

    /** Each agency's one free base plan site: one row per agency, so a second site cannot be chosen. */
    private const FREE_PLANS = <<<'SQL'
CREATE TABLE IF NOT EXISTS mod_agencydiscount_free_plans (
  client_id INT NOT NULL PRIMARY KEY,
  service_id INT NOT NULL,
  updated_at DATETIME NOT NULL
) DEFAULT CHARSET=utf8mb4
SQL;

    /**
     * 0.2.1 lets an invoice hold one record per discount line (a taxed and an untaxed one). The unique
     * (invoice_id, line) key keeps the first-writer-wins claim on line 0 that the invoice_id primary key gave.
     */
    private const INVOICES_0_2_1 = 'ALTER TABLE mod_agencydiscount_invoices'
        . ' DROP PRIMARY KEY,'
        . ' ADD COLUMN id INT NOT NULL AUTO_INCREMENT PRIMARY KEY FIRST,'
        . ' ADD COLUMN line TINYINT NOT NULL DEFAULT 0 AFTER invoice_id,'
        . ' ADD COLUMN taxed TINYINT(1) NOT NULL DEFAULT 0 AFTER item_id,'
        . ' ADD UNIQUE KEY idx_invoice_line (invoice_id, line)';

    /** Records written before 0.2.1 take the taxed flag of the line they describe, so the stored history matches the invoices. */
    private const INVOICES_0_2_1_TAXED = 'UPDATE mod_agencydiscount_invoices r JOIN tblinvoiceitems i ON i.id = r.item_id SET r.taxed = i.taxed';

    /** 0.3.0 indexes the records by client: the client area's "Saved in <year>" and the invoice preview filter on client_id. */
    public const INVOICES_0_3_0_INDEX = 'ALTER TABLE mod_agencydiscount_invoices ADD KEY idx_client (client_id)';
    public const INVOICES_TABLE = 'mod_agencydiscount_invoices';
    public const CLIENT_INDEX = 'idx_client';

    public static function install(Repository $repo): void
    {
        foreach (self::createStatements() as $sql) {
            $repo->execute($sql);
        }
    }

    /** Creates the free plans table when it is not there: the 0.4.0 upgrade step, run early by a Settings save that names a base plan product. */
    public static function ensureFreePlans(Repository $repo): void
    {
        if (!$repo->hasColumn('mod_agencydiscount_free_plans', 'service_id')) {
            $repo->execute(self::FREE_PLANS);
        }
    }

    public static function uninstall(Repository $repo): void
    {
        foreach (self::dropStatements() as $sql) {
            $repo->execute($sql);
        }
    }

    /** @return list<string> */
    public static function createStatements(): array
    {
        return [self::CLIENTS, self::LOG, self::INVOICES, self::FREE_PLANS];
    }

    /**
     * The steps that bring the tables of an install at version $from up to date, in order, each
     * with its statements and the sentence the activity log gets when it runs; empty when nothing
     * changes. A step with "unless" runs only while the table lacks that column or index (Upgrade
     * checks), so a repeated upgrade from the same version, as WHMCS makes after a failure before
     * the version row is written, adds nothing twice and raises nothing; the one statement without
     * a guard (the taxed-flag backfill) is an UPDATE that is safe to run again.
     *
     * @return list<array{sentence: string, statements: list<string>, unless?: array{'column'|'index', string, string}}>
     */
    public static function upgradeSteps(string $from): array
    {
        $steps = [];
        if (version_compare($from, '0.2.1', '<')) {
            $steps[] = [
                'sentence' => 'mod_agencydiscount_invoices now holds one row per discount line (columns id, line and taxed added)',
                'statements' => [self::INVOICES_0_2_1],
                'unless' => ['column', self::INVOICES_TABLE, 'line'],
            ];
            $steps[] = [
                'sentence' => 'records written before 0.2.1 took the taxed flag of their invoice line',
                'statements' => [self::INVOICES_0_2_1_TAXED],
            ];
        }
        if (version_compare($from, '0.3.0', '<')) {
            $steps[] = [
                'sentence' => 'index idx_client (client_id) added to mod_agencydiscount_invoices',
                'statements' => [self::INVOICES_0_3_0_INDEX],
                'unless' => ['index', self::INVOICES_TABLE, self::CLIENT_INDEX],
            ];
        }
        if (version_compare($from, '0.4.0', '<')) {
            $steps[] = [
                'sentence' => 'table mod_agencydiscount_free_plans added (each agency\'s free base plan site)',
                'statements' => [self::FREE_PLANS],
                'unless' => ['column', 'mod_agencydiscount_free_plans', 'service_id'],
            ];
        }
        return $steps;
    }

    /**
     * Every statement of upgradeSteps($from) in order, before any guard (a test helper).
     *
     * @return list<string>
     */
    public static function upgradeStatements(string $from): array
    {
        return array_merge([], ...array_column(self::upgradeSteps($from), 'statements'));
    }

    /** @return list<string> */
    public static function dropStatements(): array
    {
        return array_map(static fn (string $table): string => 'DROP TABLE IF EXISTS ' . $table, self::TABLES);
    }
}
