<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace AgencyDiscount;

/**
 * The data seam. Amounts are two-place decimal strings, dates are 'Y-m-d'
 * strings or null, datetimes are 'Y-m-d H:i:s'. Production binds this to the
 * WHMCS database; tests use ArrayRepository. An invoice has one record per
 * discount line: line 0, and line 1 when it mixes taxed and untaxed qualifying lines.
 *
 * @phpstan-type AgencyRow array{clientId:int, approved:bool, note:string, approvedBy:string, approvedAt:?string, effectiveFrom:?string, currency:string, spend:string, tierIndex:?int, tierPercent:?string, countedServices:int, countedAddons:int, calculatedAt:?string, updatedAt:string}
 * @phpstan-type InvoiceRecordRow array{invoiceId:int, line:int, clientId:int, itemId:?int, taxed:bool, tierIndex:int, percent:string, base:string, amount:string, dryRun:bool, createdAt:string}
 * @phpstan-type ClientRecordRow array{invoiceId:int, line:int, clientId:int, itemId:?int, taxed:bool, tierIndex:int, percent:string, base:string, amount:string, dryRun:bool, createdAt:string, invoiceStatus:?string, lineOnInvoice:bool, lineInvoiceId:?int}
 * @phpstan-type LogEvent array{clientId:?int, invoiceId:?int, event:string, detail:array<string,mixed>, actor:string, createdAt:string}
 */
interface Repository
{
    /**
     * The invoice statuses under which an applied discount counts as saved: the invoice is issued and
     * stands (paid, or still to be paid). Draft, Cancelled and Refunded invoices do not count. Used by
     * appliedDiscountTotal() (inlined in Sql::APPLIED_DISCOUNT_TOTAL) and by the detail page's per-record state.
     */
    public const SAVED_STATUSES = ['Paid', 'Unpaid', 'Payment Pending', 'Collections'];

    /** @return array{id:int, name:string, currency:string, currencyId:int}|null  name = companyname if non-empty else "firstname lastname" trimmed */
    public function client(int $clientId): ?array;

    /** @return list<array{id:int, productId:int, groupId:int, productName:string, domain:string, amount:string, billingCycle:string, status:string, nextInvoiceDate:?string, promoId:int}> */
    public function services(int $clientId): array;

    /** @return list<array{id:int, hostingId:int, addonId:int, addonName:string, domain:string, recurring:string, billingCycle:string, status:string, nextInvoiceDate:?string}> */
    public function addons(int $clientId): array;

    /** @return array{id:int, clientId:int, status:string, dueDate:?string, paymentMethod:string}|null  paymentMethod is the invoice's gateway, '' when none */
    public function invoice(int $invoiceId): ?array;

    /** @return list<array{id:int, type:string, relId:int, description:string, amount:string, taxed:int}> */
    public function invoiceItems(int $invoiceId): array;

    /** @return int the new tblinvoiceitems id */
    public function addInvoiceItem(int $invoiceId, int $clientId, string $type, int $relId, string $description, string $amount, int $taxed, ?string $dueDate, string $paymentMethod): int;

    /**
     * Has WHMCS recompute an invoice's subtotal, tax and total from its lines (it does this itself
     * after the InvoiceCreation hook; a line added outside that hook needs this call). False when
     * WHMCS could not do it, so the caller can say so.
     */
    public function refreshInvoiceTotals(int $invoiceId): bool;

    /** @return AgencyRow|null */
    public function agency(int $clientId): ?array;

    /** @return list<AgencyRow> approved rows only, ascending clientId */
    public function approvedAgencies(): array;

    /**
     * Writes the whole row (an upsert by clientId). Development and rehearsal only (the CLI and the
     * tests build rows with it): production code writes the approval columns with saveApproval()
     * and the figures with saveCalculation(), so neither write can undo the other.
     *
     * @param AgencyRow $row
     */
    public function saveAgency(array $row): void;

    /**
     * Writes the approval columns only (approved, note, approved_by, approved_at, effective_from,
     * updated_at), inserting the row when it does not exist, so a recalculation saved while the
     * profile form was open is not written over (the mirror image of saveCalculation()).
     *
     * @param array{approved:bool, note:string, approvedBy:string, approvedAt:?string, effectiveFrom:?string, updatedAt:string} $approval
     */
    public function saveApproval(int $clientId, array $approval): void;

    /**
     * Writes only the computed columns of an existing agency row (currency, spend, tier, counts,
     * calculatedAt, updatedAt); approval, note, start date and approver are left as stored, so a
     * recalculation racing an approval change cannot undo it. Does nothing when the row is absent.
     *
     * @param array{currency:string, spend:string, tierIndex:?int, tierPercent:?string, countedServices:int, countedAddons:int, calculatedAt:string, updatedAt:string} $calculation
     */
    public function saveCalculation(int $clientId, array $calculation): void;

    /** The service an agency chose as its one free base plan site, or null. */
    public function freeBaseService(int $clientId): ?int;

    /** Stores the agency's free base plan site, replacing any earlier one; null removes it. */
    public function saveFreeBaseService(int $clientId, ?int $serviceId, string $updatedAt): void;

    /**
     * A product's price for one billing period of a cycle ('Monthly' … 'Triennially') in a currency,
     * from WHMCS's own product pricing; null when the cycle has no price there (WHMCS stores -1 for a
     * cycle that is not offered) or the cycle is not a recurring one.
     */
    public function productPrice(int $productId, int $currencyId, string $billingCycle): ?string;

    /** @param LogEvent $event */
    public function log(array $event): void;

    /**
     * Deletes at most $limit change log entries created before $before ('Y-m-d H:i:s'), leaving the
     * 'log_pruned' bookkeeping entries alone, and returns how many went; Module::pruneLog() calls it
     * until a batch comes back short, so one long-overdue prune never locks the table for one huge
     * DELETE, and writes a 'log_pruned' entry only when real entries went.
     */
    public function pruneLog(string $before, int $limit): int;

    /** Deletes the 'log_pruned' bookkeeping entries created before $before; they are few and are not counted or recorded. */
    public function prunePruneRecords(string $before): void;

    /**
     * @param string|null $event only entries of this event when given
     * @return list<array{id:int, clientId:?int, invoiceId:?int, event:string, detail:array<string,mixed>, actor:string, createdAt:string}> newest first
     */
    public function logEntries(?int $clientId, int $limit, int $offset = 0, ?string $event = null): array;

    /** @return InvoiceRecordRow|null line 0 of the invoice, null when the module never recorded it; any record means the invoice was handled */
    public function invoiceRecord(int $invoiceId): ?array;

    /** @return list<InvoiceRecordRow> every record of the invoice, ascending line */
    public function invoiceRecordLines(int $invoiceId): array;

    /**
     * First-writer-wins claim on an invoice: inserts a placeholder record for
     * line 0 (itemId null, taxed false, tierIndex 0, percent/base/amount '0.00',
     * dryRun false) only when the invoice has no line 0 yet. Production binds
     * this to INSERT IGNORE on the unique (invoice_id, line) key.
     *
     * @return bool true when this call claimed the invoice, false when a record already existed
     */
    public function claimInvoice(int $invoiceId, int $clientId, string $createdAt): bool;

    /** @param InvoiceRecordRow $row  upsert by invoiceId and line */
    public function saveInvoiceRecord(array $row): void;

    /**
     * @param 'group'|'product'|'addon' $kind
     * @param list<int> $ids
     * @return array<int,string> id => name, only ids that exist
     */
    public function lookupNames(string $kind, array $ids): array;

    /** @return list<string> currency codes in id order */
    public function currencyCodes(): array;

    /**
     * Every product group in WHMCS display order; activeServices counts the services (tblhosting
     * rows) in the group whose status is Active.
     *
     * @return list<array{id:int, name:string, hidden:bool, activeServices:int}>
     */
    public function productGroups(): array;

    /** @return list<array{id:int, groupId:int, name:string}> every product, by group then display order */
    public function products(): array;

    /** @return list<array{id:int, name:string}> every product add-on, by name */
    public function addonCatalog(): array;

    /**
     * @return list<array{id:int, code:string, rate:string, isDefault:bool}> in id order; rate is the WHMCS
     *         exchange rate against the default currency (whose own rate is 1.00000) as a five-place decimal string
     */
    public function currencies(): array;

    /** @return array<string,string> the module's stored settings, setting => value; keys never stored are absent */
    public function settings(): array;

    /** @param array<string,string> $settings setting => value; each key is updated or inserted, other keys are untouched */
    public function saveSettings(array $settings): void;

    /** @param list<string> $keys setting rows to remove; a key with no row is ignored */
    public function deleteSettings(array $keys): void;

    /** Whether the table has an index of that name (the upgrade adds an index only once; MySQL has no ADD INDEX IF NOT EXISTS). */
    public function hasIndex(string $table, string $index): bool;

    /** Whether the table has a column of that name (an upgrade step that adds columns runs only once). */
    public function hasColumn(string $table, string $column): bool;

    /**
     * Every discount record of a client, newest first, with whether its discount line still exists,
     * the invoice that line is on now (lineInvoiceId: the record's invoice unless WHMCS moved the
     * line, null when the line is gone) and that invoice's current status (null when the invoice is
     * gone); the agency detail view lists them and marks the ones appliedDiscountTotal() leaves out.
     *
     * @return list<ClientRecordRow>
     */
    public function clientInvoiceRecords(int $clientId): array;

    /** @return int how many distinct invoices the module log has an entry for */
    public function invoicesChecked(): int;

    /** @return int|null the admin's role id (tbladmins.roleid), null when there is no such admin */
    public function adminRoleId(int $adminId): ?int;

    /**
     * The discount the module added to the client's invoices (applied rows, not dry runs, every line
     * of an invoice) created on or after $fromDate ('Y-m-d'), as a positive two-place amount; '0.00'
     * when there are none. A record counts only while its discount line is still on the invoice and
     * the invoice is not Cancelled or Refunded.
     */
    public function appliedDiscountTotal(int $clientId, string $fromDate): string;

    /**
     * Runs $work in one database transaction and returns its result: committed when it returns,
     * rolled back (and the exception rethrown) when it throws. Production binds this to the WHMCS
     * connection's transaction(); ArrayRepository restores its invoice and record state on a throw.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function transaction(callable $work): mixed;

    /** Runs one DDL statement. ArrayRepository records it in $executed. */
    public function execute(string $sql): void;
}
