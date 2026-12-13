<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace AgencyDiscount;

/**
 * Raw statements against WHMCS and module tables. Kept as constants so the
 * integration test can run each one against a real database and compare the
 * column names with expectedColumns().
 */
final class Sql
{
    public const CLIENT = 'SELECT c.id, c.firstname, c.lastname, c.companyname, c.currency AS currency_id, cu.code AS currency FROM tblclients c LEFT JOIN tblcurrencies cu ON cu.id = c.currency WHERE c.id = ?';
    public const SERVICES = 'SELECT h.id, h.packageid AS product_id, p.gid AS group_id, p.name AS product_name, h.domain, h.amount, h.billingcycle, h.domainstatus AS status, h.nextinvoicedate, h.promoid FROM tblhosting h JOIN tblproducts p ON p.id = h.packageid WHERE h.userid = ? ORDER BY h.id';
    public const ADDONS = 'SELECT a.id, a.hostingid, a.addonid, ad.name AS addon_name, COALESCE(h.domain, \'\') AS domain, a.recurring, a.billingcycle, a.status, a.nextinvoicedate FROM tblhostingaddons a JOIN tbladdons ad ON ad.id = a.addonid LEFT JOIN tblhosting h ON h.id = a.hostingid WHERE a.userid = ? OR h.userid = ? ORDER BY a.id';
    public const INVOICE = 'SELECT id, userid AS client_id, status, duedate, paymentmethod FROM tblinvoices WHERE id = ?';
    public const INVOICE_ITEMS = 'SELECT id, type, relid, description, amount, taxed FROM tblinvoiceitems WHERE invoiceid = ? ORDER BY id';
    public const GROUP_NAMES = 'SELECT id, name FROM tblproductgroups WHERE id IN (%s)';
    public const PRODUCT_NAMES = 'SELECT id, name FROM tblproducts WHERE id IN (%s)';
    public const ADDON_NAMES = 'SELECT id, name FROM tbladdons WHERE id IN (%s)';
    public const CURRENCIES = 'SELECT id, code, rate, `default` AS is_default FROM tblcurrencies ORDER BY id';
    public const PRODUCT_GROUPS = 'SELECT g.id, g.name, g.hidden, (SELECT COUNT(*) FROM tblhosting h JOIN tblproducts p ON p.id = h.packageid WHERE p.gid = g.id AND h.domainstatus = \'Active\') AS active_services FROM tblproductgroups g ORDER BY g.`order`, g.id';
    public const PRODUCTS = 'SELECT id, gid AS group_id, name FROM tblproducts ORDER BY gid, `order`, id';
    public const ADDON_CATALOG = 'SELECT id, name FROM tbladdons ORDER BY name, id';
    public const SETTINGS = 'SELECT setting, value FROM tbladdonmodules WHERE module = ?';
    /** One row when the current database's table has an index of that name. */
    public const INDEX_EXISTS = 'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1';
    /** One row when the current database's table has a column of that name. */
    public const COLUMN_EXISTS = 'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1';
    public const ADMIN_ROLE = 'SELECT roleid FROM tbladmins WHERE id = ?';
    /** A product's prices in one currency, one column per recurring cycle (WHMCS's own pricing table). */
    public const PRODUCT_PRICE = 'SELECT monthly, quarterly, semiannually, annually, biennially, triennially FROM tblpricing WHERE type = \'product\' AND relid = ? AND currency = ?';
    /** Only records whose discount line is still on the invoice, on an invoice that is not cancelled or refunded. */
    /**
     * "Saved in <year>": applied (not dry-run) records written since the date, whose discount line
     * still exists (followed by its id, so a line WHMCS moved to another invoice by merging still
     * counts) and whose invoice stands (Repository::SAVED_STATUSES; SqlTest checks the list below is
     * that one). The type guard keeps a reused item id of another kind from counting.
     */
    public const APPLIED_DISCOUNT_TOTAL = 'SELECT COALESCE(SUM(r.amount), 0) AS total FROM mod_agencydiscount_invoices r JOIN tblinvoiceitems ii ON ii.id = r.item_id AND ii.type = \'' . InvoiceDiscounter::ITEM_TYPE . '\' JOIN tblinvoices i ON i.id = ii.invoiceid WHERE r.client_id = ? AND r.dry_run = 0 AND r.created_at >= ? AND i.status IN (\'Paid\', \'Unpaid\', \'Payment Pending\', \'Collections\')';
    /** The records with the discount line's current invoice (the line followed by its id) and that invoice's status; the record's own invoice when the line is gone. */
    public const CLIENT_INVOICE_RECORDS = 'SELECT r.invoice_id, r.line, r.client_id, r.item_id, r.taxed, r.tier_index, r.percent, r.base, r.amount, r.dry_run, r.created_at, i.status AS invoice_status, ii.id AS item_present, ii.invoiceid AS line_invoice_id FROM mod_agencydiscount_invoices r LEFT JOIN tblinvoiceitems ii ON ii.id = r.item_id AND ii.type = \'' . InvoiceDiscounter::ITEM_TYPE . '\' LEFT JOIN tblinvoices i ON i.id = COALESCE(ii.invoiceid, r.invoice_id) WHERE r.client_id = ? ORDER BY r.created_at DESC, r.invoice_id DESC, r.line';
    public const CLAIM_INVOICE = 'INSERT IGNORE INTO mod_agencydiscount_invoices (invoice_id, line, client_id, item_id, taxed, tier_index, percent, base, amount, dry_run, created_at) VALUES (?, 0, ?, NULL, 0, 0, 0.00, 0.00, 0.00, 0, ?)';

    /**
     * @param list<int> $ids
     * @return string comma-separated "?" placeholders, one per id; "NULL" when there are none (IN (NULL) matches nothing)
     */
    public static function placeholders(array $ids): string
    {
        return $ids === [] ? 'NULL' : implode(',', array_fill(0, count($ids), '?'));
    }

    /** Statements on the module's own tables, which only exist once the module is activated. */
    public static function onModuleTables(string $statement): bool
    {
        return str_contains($statement, 'mod_agencydiscount_');
    }

    /**
     * Statements that return no rows map to an empty list.
     *
     * @return array<string, list<string>> constant name => expected column names
     */
    public static function expectedColumns(): array
    {
        return [
            'CLIENT' => ['id', 'firstname', 'lastname', 'companyname', 'currency_id', 'currency'],
            'SERVICES' => ['id', 'product_id', 'group_id', 'product_name', 'domain', 'amount', 'billingcycle', 'status', 'nextinvoicedate', 'promoid'],
            'ADDONS' => ['id', 'hostingid', 'addonid', 'addon_name', 'domain', 'recurring', 'billingcycle', 'status', 'nextinvoicedate'],
            'INVOICE' => ['id', 'client_id', 'status', 'duedate', 'paymentmethod'],
            'INVOICE_ITEMS' => ['id', 'type', 'relid', 'description', 'amount', 'taxed'],
            'GROUP_NAMES' => ['id', 'name'],
            'PRODUCT_NAMES' => ['id', 'name'],
            'ADDON_NAMES' => ['id', 'name'],
            'CURRENCIES' => ['id', 'code', 'rate', 'is_default'],
            'PRODUCT_GROUPS' => ['id', 'name', 'hidden', 'active_services'],
            'PRODUCTS' => ['id', 'group_id', 'name'],
            'ADDON_CATALOG' => ['id', 'name'],
            'SETTINGS' => ['setting', 'value'],
            'INDEX_EXISTS' => ['1'],
            'COLUMN_EXISTS' => ['1'],
            'ADMIN_ROLE' => ['roleid'],
            'PRODUCT_PRICE' => ['monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'],
            'APPLIED_DISCOUNT_TOTAL' => ['total'],
            'CLIENT_INVOICE_RECORDS' => ['invoice_id', 'line', 'client_id', 'item_id', 'taxed', 'tier_index', 'percent', 'base', 'amount', 'dry_run', 'created_at', 'invoice_status', 'item_present', 'line_invoice_id'],
            'CLAIM_INVOICE' => [],
        ];
    }
}
