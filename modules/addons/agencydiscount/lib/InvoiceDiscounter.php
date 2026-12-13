<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace AgencyDiscount;

/**
 * Adds one negative "Agency Discount" line to an invoice, or two when the
 * qualifying lines mix taxed and untaxed items (WHMCS taxes per line, so one
 * taxed line would lower the tax by the discount on untaxed items too). Each
 * invoice is discounted once ever: the invoice record is the idempotence guard.
 */
final class InvoiceDiscounter
{
    public const ITEM_TYPE = 'AgencyDiscount';

    private readonly FreeBasePlan $freePlan;

    public function __construct(
        private readonly Repository $repo,
        private readonly Config $config,
        private readonly Recalculator $recalculator,
        private readonly Clock $clock,
        private readonly ActivityLog $activity,
    ) {
        $this->freePlan = new FreeBasePlan($repo, $config);
    }

    /**
     * @param bool $forceDryRun true from the CLI rehearsal: never writes to tblinvoiceitems even when the setting is off
     * @throws ClientNotFound
     */
    public function apply(int $invoiceId, string $source, string $actor, bool $forceDryRun = false): DiscountOutcome
    {
        $invoice = $this->repo->invoice($invoiceId);
        if ($invoice === null) {
            $this->log(null, $invoiceId, 'invoice_not_found', [], $actor);
            return DiscountOutcome::skipped('invoice_not_found');
        }
        $clientId = $invoice['clientId'];

        $existing = $this->repo->invoiceRecord($invoiceId);
        if ($existing !== null) {
            $this->log($clientId, $invoiceId, 'already_processed', ['dryRun' => $existing['dryRun']], $actor);
            return DiscountOutcome::skipped('already_processed');
        }

        $agency = $this->repo->agency($clientId);
        if ($agency === null || !$agency['approved']) {
            return DiscountOutcome::skipped('not_approved');
        }

        $report = $this->recalculator->recalculate($clientId, $actor);
        $items = $this->repo->invoiceItems($invoiceId);

        // The agency's free base plan site: its hosting line less the base plan's price. The discount
        // below only sees what that and the site's own promotion leave of the line (the free line is
        // at most the line less the promotion; a promotion that took the whole line leaves nothing).
        $free = $this->freeLine($invoiceId, $clientId, $report, $items, $actor);
        if ($free !== null) {
            $items[$free['index']]['amount'] = bcsub(bcadd($items[$free['index']]['amount'], $free['promotion'], 2), $free['line']['amount'] ?? '0.00', 2);
            if ($free['line'] === null) {
                $free = null;
            }
        }

        $discount = $this->discountLines($invoice, $agency, $report, $items, $source);
        if ($discount['skip'] !== null && $free === null) {
            [$event, $skipDetail] = $discount['skip'];
            $this->log($clientId, $invoiceId, $event, $skipDetail, $actor);
            return DiscountOutcome::skipped($event);
        }
        $lines = $discount['lines'];
        $tier = $discount['tier'];

        // A group whose discount rounds to nothing gets no line, so its amounts are not in the base either.
        $base = Money::sum(...array_column($lines, 'base'));
        $amount = Money::sum(...array_column($lines, 'amount'));
        $counted = array_sum(array_column($lines, 'countedLines'));
        $detail = [
            'base' => $base,
            'amount' => $amount,
            'percent' => $lines === [] ? null : $tier?->percent,
            'tierIndex' => $lines === [] ? null : $tier?->index,
            'countedLines' => $counted,
            'pendingLines' => $discount['pendingLines'],
            'pendingSpend' => $discount['pendingSpend'],
        ];
        if (count($lines) === 1) {
            $detail['description'] = $lines[0]['description'];
        }
        if ($free !== null) {
            $detail['freePlan'] = $free['line']['amount'];
            $detail['freeService'] = $free['serviceId'];
            if ($discount['skip'] !== null) {
                $detail['discountSkipped'] = $discount['skip'][0]; // why this invoice got the free line alone
            }
        }
        $detail['source'] = $source;
        $now = $this->clock->now()->format('Y-m-d H:i:s');
        $freeLine = $free['line'] ?? null;
        $allLines = $freeLine === null ? $lines : [...$lines, $freeLine];
        $percent = $lines === [] ? null : $tier?->percent;

        if ($this->config->dryRun || $forceDryRun) {
            if (!$forceDryRun) {
                foreach ($allLines as $n => $line) {
                    $this->saveRecord($invoiceId, $n, $clientId, $line, $tier, true, $now);
                }
            }
            $this->log($clientId, $invoiceId, 'dry_run', $detail + self::linesDetail($lines) + ['forced' => $forceDryRun], $actor);
            return new DiscountOutcome(DiscountOutcome::DRY_RUN, 'dry_run', $base, $amount, $percent, $counted, null, $lines, $freeLine);
        }

        foreach ($this->repo->invoiceItems($invoiceId) as $item) {
            if ($item['type'] === self::ITEM_TYPE) {
                $this->log($clientId, $invoiceId, 'already_processed', ['existingLine' => true], $actor);
                return DiscountOutcome::skipped('already_processed');
            }
        }
        // Claim, discount lines and their records commit together: a failed insert rolls the claim back,
        // so the invoice is not left with a placeholder record that blocks a later attempt. The failure
        // is then written to the change log as apply_failed, after the module's own transaction (or
        // savepoint) has rolled back, so the Overview can list the invoice with a Retry button; the
        // exception still reaches the caller, and a failing log write never replaces it.
        try {
            $written = $this->applyLines($invoiceId, $clientId, $allLines, $tier, $invoice, $now);
        } catch (\Throwable $e) {
            try {
                $this->log($clientId, $invoiceId, 'apply_failed', $detail + ['message' => $e->getMessage(), 'error' => get_class($e), 'lineCount' => count($allLines)], $actor);
            } catch (\Throwable) {
                // The connection may be gone: the original failure is the one to report.
            }
            throw $e;
        }
        if ($written === null) {
            $this->log($clientId, $invoiceId, 'already_processed', ['claimed' => false], $actor);
            return DiscountOutcome::skipped('already_processed');
        }
        $lines = array_slice($written, 0, count($lines));
        $freeWritten = $freeLine === null ? null : $written[count($lines)];
        $itemIds = array_map(static fn (array $line): int => (int) $line['itemId'], $written);
        $applied = $detail + self::linesDetail($lines);
        if (count($lines) === 1) {
            $applied['itemId'] = $itemIds[0];
        }
        if ($freeLine !== null) {
            $applied['freePlanItemId'] = $itemIds[count($lines)];
        }
        $this->log($clientId, $invoiceId, 'applied', $applied, $actor);
        if ($this->config->activityLog) {
            if ($lines !== [] && $tier !== null) {
                $discountIds = array_slice($itemIds, 0, count($lines));
                $this->activity->log(sprintf(
                    'Agency Discount: %s%% (%s %s) added to invoice #%d as %s %s',
                    Money::formatPercent($tier->percent),
                    $report->currency,
                    $amount,
                    $invoiceId,
                    count($discountIds) === 1 ? 'line' : 'lines',
                    implode(' and ', $discountIds),
                ), $clientId);
            }
            if ($freeLine !== null) {
                $this->activity->log(sprintf(
                    'Agency Discount: free base plan (%s %s) added to invoice #%d as line %d',
                    $report->currency,
                    $freeLine['amount'],
                    $invoiceId,
                    $itemIds[count($lines)],
                ), $clientId);
            }
        }
        return new DiscountOutcome(DiscountOutcome::APPLIED, 'applied', $base, $amount, $percent, $counted, $itemIds[0], $lines, $freeWritten);
    }

    /**
     * The free base plan line for the agency's chosen site when this invoice bills that site's own
     * hosting (the first positive Hosting line for it), with the index of that line in $items; null
     * otherwise. The site's status does not matter (a suspended site keeps its line), and a promotion
     * on the site leaves the free line at most what the promotion did not take off: when that is
     * nothing, 'line' is null. A site whose cycle the base plan has no price for bills in full and is
     * logged.
     *
     * @param list<array{id:int, type:string, relId:int, description:string, amount:string, taxed:int}> $items
     * @return array{index:int, serviceId:int, promotion:string, line:array{taxed:int, base:string, amount:string, countedLines:int, description:string, itemId:?int}|null}|null
     */
    private function freeLine(int $invoiceId, int $clientId, SpendReport $report, array $items, string $actor): ?array
    {
        $service = $this->freePlan->service($clientId);
        $client = $this->repo->client($clientId);
        if ($service === null || $client === null) {
            return null;
        }
        $serviceId = $service['id'];
        $promotion = '0.00';
        foreach ($items as $item) {
            if ($item['type'] === 'PromoHosting' && $item['relId'] === $serviceId) {
                $promotion = bcadd($promotion, $item['amount'], 2); // negative: what the promotion takes off
            }
        }
        foreach ($items as $index => $item) {
            if ($item['type'] !== 'Hosting' || $item['relId'] !== $serviceId || !Money::isPositive($item['amount'])) {
                continue;
            }
            $credit = $this->freePlan->credit($client['currencyId'], $service['billingCycle'], bcadd($item['amount'], $promotion, 2));
            if ($credit === null) {
                $this->log($clientId, $invoiceId, 'free_plan_no_price', ['serviceId' => $serviceId, 'domain' => $service['domain'], 'billingCycle' => $service['billingCycle'], 'currency' => $report->currency], $actor);
                return null;
            }
            if (!Money::isPositive($credit)) {
                return ['index' => $index, 'serviceId' => $serviceId, 'promotion' => $promotion, 'line' => null];
            }
            return ['index' => $index, 'serviceId' => $serviceId, 'promotion' => $promotion, 'line' => [
                'taxed' => $item['taxed'] === 1 ? 1 : 0,
                'base' => $credit,
                'amount' => $credit,
                'countedLines' => 0,
                'description' => FreeBasePlan::description($service['domain'], $service['productName']),
                'itemId' => null,
            ]];
        }
        return null;
    }

    /**
     * The percentage discount lines for the invoice's qualifying lines, or the reason there are none
     * ('skip': the change-log event and its detail).
     *
     * @param array{id:int, clientId:int, status:string, dueDate:?string, paymentMethod:string} $invoice
     * @param array{effectiveFrom:?string} $agency
     * @param list<array{id:int, type:string, relId:int, description:string, amount:string, taxed:int}> $items
     * @return array{lines: list<array{taxed:int, base:string, amount:string, countedLines:int, description:string, itemId:?int}>, tier: ?Tier, pendingLines: int, pendingSpend: string, skip: array{0:string, 1:array<string,mixed>}|null}
     */
    private function discountLines(array $invoice, array $agency, SpendReport $report, array $items, string $source): array
    {
        $none = static fn (string $event, array $detail, ?Tier $tier = null, string $pendingSpend = '0.00'): array => ['lines' => [], 'tier' => $tier, 'pendingLines' => 0, 'pendingSpend' => $pendingSpend, 'skip' => [$event, $detail]];

        // A new order is invoiced while its items are still Pending, outside the counted spend. With
        // "Discount new orders" on, the pending qualifying items billed on this invoice join the
        // discount base, and their monthly equivalent joins the spend the tier is chosen on, so a
        // first large order can earn a tier. The stored agency tier stays on counted spend alone.
        $pendingServices = $this->config->newOrders ? $report->pendingServiceMonthly() : [];
        $pendingAddons = $this->config->newOrders ? $report->pendingAddonMonthly() : [];
        $pendingOnInvoice = [];
        foreach ($items as $item) {
            if ($item['type'] === 'Hosting' && isset($pendingServices[$item['relId']])) {
                $pendingOnInvoice['s' . $item['relId']] = $pendingServices[$item['relId']];
            } elseif ($item['type'] === 'Addon' && isset($pendingAddons[$item['relId']])) {
                $pendingOnInvoice['a' . $item['relId']] = $pendingAddons[$item['relId']];
            }
        }
        $pendingSpend = Money::sum(...array_values($pendingOnInvoice));
        $tier = $pendingOnInvoice === []
            ? $report->tier
            : $this->config->tiers->tierFor($report->currency, Money::sum($report->monthlySpend, $pendingSpend));
        if ($tier === null) {
            return $none('no_tier', [
                'spend' => $report->monthlySpend,
                'pendingSpend' => $pendingSpend,
                'currency' => $report->currency,
                'currencyHasTiers' => $report->currencyHasTiers,
            ], null, $pendingSpend);
        }

        // The start date is compared with the invoice's due date (the day the billed period starts),
        // so a renewal generated in advance for a period after the start date is discounted.
        $today = $this->clock->now()->format('Y-m-d');
        $dueDate = $invoice['dueDate'];
        $effectiveFrom = $agency['effectiveFrom'];
        if ($effectiveFrom !== null && substr($dueDate ?? $today, 0, 10) < substr($effectiveFrom, 0, 10)) {
            return $none('not_yet_effective', [
                'effectiveFrom' => $effectiveFrom,
                'dueDate' => $dueDate,
                'today' => $today,
                'source' => $source,
            ], $tier, $pendingSpend);
        }

        // A promotion only reduced this invoice when it carries a PromoHosting line for the service;
        // the service's promotion id alone can outlive the promotion's recurring period.
        $promoted = [];
        foreach ($items as $item) {
            if ($item['type'] === 'PromoHosting') {
                $promoted[$item['relId']] = true;
            }
        }
        // A counted item and a pending item are never the same item (SpendCalculator keeps them
        // exclusive), and each line is examined once, so no line can enter the base twice.
        $serviceIds = $report->serviceIds();
        $addonIds = $report->addonIds();
        $qualifying = [];
        $pendingLines = 0;
        foreach ($items as $item) {
            if (!Money::isPositive($item['amount'])) {
                continue;
            }
            $isPending = ($item['type'] === 'Hosting' && isset($pendingServices[$item['relId']]))
                || ($item['type'] === 'Addon' && isset($pendingAddons[$item['relId']]));
            $isService = $item['type'] === 'Hosting'
                && (in_array($item['relId'], $serviceIds, true) || isset($pendingServices[$item['relId']]))
                && ($this->config->stackWithPromotions || !isset($promoted[$item['relId']]));
            $isAddon = $item['type'] === 'Addon'
                && (in_array($item['relId'], $addonIds, true) || isset($pendingAddons[$item['relId']]));
            if ($isService || $isAddon) {
                $qualifying[] = $item;
                if ($isPending) {
                    $pendingLines++;
                }
            }
        }
        if ($qualifying === []) {
            return $none('no_qualifying_lines', ['itemTypes' => array_column($items, 'type')], $tier, $pendingSpend);
        }

        // One discount line per tax treatment, untaxed first; an invoice whose qualifying lines share
        // one treatment gets exactly one line, as before 0.2.1.
        $groups = [];
        foreach ($qualifying as $item) {
            $groups[$item['taxed'] === 1 ? 1 : 0][] = $item;
        }
        ksort($groups);
        $lines = [];
        foreach ($groups as $taxed => $groupItems) {
            $lineBase = Money::sum(...array_column($groupItems, 'amount'));
            $lineAmount = Money::percentOf($lineBase, $tier->percent);
            if (!Money::isPositive($lineAmount)) {
                continue;
            }
            $lines[] = [
                'taxed' => $taxed,
                'base' => $lineBase,
                'amount' => $lineAmount,
                'countedLines' => count($groupItems),
                'description' => $this->config->description(Money::formatPercent($tier->percent), count($groupItems)),
                'itemId' => null,
            ];
        }
        if ($lines === []) {
            return $none('zero_amount', ['base' => Money::sum(...array_column($qualifying, 'amount')), 'percent' => $tier->percent], $tier, $pendingSpend);
        }
        return ['lines' => $lines, 'tier' => $tier, 'pendingLines' => $pendingLines, 'pendingSpend' => $pendingSpend, 'skip' => null];
    }

    /**
     * The transaction: claim the invoice, add the discount lines, record them; null when another
     * request claimed the invoice first.
     *
     * @param list<array{taxed:int, base:string, amount:string, countedLines:int, description:string, itemId:?int}> $lines
     * @param array{id:int, clientId:int, status:string, dueDate:?string, paymentMethod:string} $invoice
     * @return list<array{taxed:int, base:string, amount:string, countedLines:int, description:string, itemId:?int}>|null
     */
    private function applyLines(int $invoiceId, int $clientId, array $lines, ?Tier $tier, array $invoice, string $now): ?array
    {
        return $this->repo->transaction(function () use ($invoiceId, $clientId, $lines, $tier, $invoice, $now): ?array {
            if (!$this->repo->claimInvoice($invoiceId, $clientId, $now)) {
                return null;
            }
            foreach ($lines as $n => $line) {
                $lines[$n]['itemId'] = $this->repo->addInvoiceItem(
                    $invoiceId,
                    $clientId,
                    self::ITEM_TYPE,
                    $clientId,
                    $line['description'],
                    Money::negate($line['amount']),
                    $line['taxed'],
                    $invoice['dueDate'],
                    $invoice['paymentMethod'],
                );
                $this->saveRecord($invoiceId, $n, $clientId, $lines[$n], $tier, false, $now);
            }
            return $lines;
        });
    }

    /**
     * The per-line detail of a change-log entry; empty for a single line, so its entry keeps the
     * shape every earlier release wrote.
     *
     * @param list<array{taxed:int, base:string, amount:string, countedLines:int, description:string, itemId:?int}> $lines
     * @return array{lines?: list<array{taxed:int, base:string, amount:string, countedLines:int, description:string, itemId:?int}>}
     */
    private static function linesDetail(array $lines): array
    {
        return count($lines) > 1 ? ['lines' => $lines] : [];
    }

    /** @param array{taxed:int, base:string, amount:string, countedLines:int, description:string, itemId:?int} $line */
    private function saveRecord(int $invoiceId, int $n, int $clientId, array $line, ?Tier $tier, bool $dryRun, string $now): void
    {
        // The free base plan line is the only line that counts no qualifying line (freeLine()).
        $free = $line['countedLines'] === 0;
        $this->repo->saveInvoiceRecord([
            'invoiceId' => $invoiceId,
            'line' => $n,
            'clientId' => $clientId,
            'itemId' => $line['itemId'],
            'taxed' => $line['taxed'] === 1,
            'tierIndex' => $free ? FreeBasePlan::RECORD_TIER : ($tier->index ?? 0),
            'percent' => $free ? FreeBasePlan::RECORD_PERCENT : ($tier->percent ?? '0.00'),
            'base' => $line['base'],
            'amount' => $line['amount'],
            'dryRun' => $dryRun,
            'createdAt' => $now,
        ]);
    }

    /** @param array<string,mixed> $detail */
    private function log(?int $clientId, int $invoiceId, string $event, array $detail, string $actor): void
    {
        $this->repo->log([
            'clientId' => $clientId,
            'invoiceId' => $invoiceId,
            'event' => $event,
            'detail' => $detail,
            'actor' => $actor,
            'createdAt' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);
    }
}
