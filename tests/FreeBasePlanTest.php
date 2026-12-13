<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace AgencyDiscount\Tests;

use AgencyDiscount\Admin\Page;
use AgencyDiscount\Admin\SettingsForm;
use AgencyDiscount\ClientArea\PageData;
use AgencyDiscount\ClientAreaTemplate;
use AgencyDiscount\ArrayRepository;
use AgencyDiscount\Config;
use AgencyDiscount\ConfigException;
use AgencyDiscount\DiscountOutcome;
use AgencyDiscount\FreeBasePlan;
use AgencyDiscount\FrozenClock;
use AgencyDiscount\LogEntry;
use AgencyDiscount\Module;
use AgencyDiscount\ProfileTab;
use AgencyDiscount\RecordingActivityLog;
use AgencyDiscount\Schema;
use AgencyDiscount\Tests\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * The agency's one free base plan: the chosen site bills at its plan's price and a
 * line takes the base plan's price off it; everything else on the invoice bills as normal.
 * Fixture prices: product 113 (sPremium-1) in ZAR, R255 a month and R2,805 a year.
 */
final class FreeBasePlanTest extends TestCase
{
    private ArrayRepository $repo;
    private RecordingActivityLog $activity;

    protected function setUp(): void
    {
        $this->repo = Fixtures::agencyRepo();
        $this->repo->prices['113:1'] = ['Monthly' => '255.00', 'Annually' => '2805.00'];
        $this->activity = new RecordingActivityLog();
        foreach ([131, 404] as $id) {
            $this->repo->saveAgency(['clientId' => $id, 'approved' => true, 'note' => '', 'approvedBy' => 'admin:1', 'approvedAt' => '2026-10-01 00:00:00', 'effectiveFrom' => null, 'currency' => '', 'spend' => '0.00', 'tierIndex' => null, 'tierPercent' => null, 'countedServices' => 0, 'countedAddons' => 0, 'calculatedAt' => null, 'updatedAt' => '2026-10-01 00:00:00']);
        }
    }

    /** @param array<string,string> $override */
    private function module(array $override = []): Module
    {
        $settings = $override + ['free_base_product' => '113', 'tiers' => '{"ZAR":[{"above":0,"percent":5}]}'] + Fixtures::settings();
        return new Module($this->repo, Config::fromSettings($settings), new FrozenClock(new \DateTimeImmutable('2026-12-25 02:00:00')), $this->activity);
    }

    /** Service 1002 (b.example, sPremium-1) as a higher plan: R510 a month, on invoice 9001 at R510. */
    private function onPremium2(): void
    {
        $this->repo->services[1002]['amount'] = '510.00';
        $this->repo->invoiceItems[9001][1]['amount'] = '510.00';
    }

    /** @return list<array{id:int, type:string, relId:int, description:string, amount:string, taxed:int}> */
    private function addedLines(int $invoiceId): array
    {
        return array_values(array_filter($this->repo->invoiceItems($invoiceId), static fn (array $i): bool => $i['type'] === 'AgencyDiscount'));
    }

    /** @return array{id:int, clientId:?int, invoiceId:?int, event:string, detail:array<string,mixed>, actor:string, createdAt:string} */
    private function lastEntry(int $clientId, string $event): array
    {
        return array_values(array_filter($this->repo->logEntries($clientId, 50), static fn (array $e): bool => $e['event'] === $event))[0];
    }

    public function testConfigReadsTheBaseProduct(): void
    {
        self::assertNull(Config::fromSettings(Fixtures::settings())->freeBaseProductId, 'off unless set');
        self::assertNull(Config::fromSettings(['free_base_product' => ''] + Fixtures::settings())->freeBaseProductId);
        self::assertSame(113, Config::fromSettings(['free_base_product' => ' 113 '] + Fixtures::settings())->freeBaseProductId);
        foreach (['x', '113,114', '0', ',', '113,'] as $bad) {
            try {
                Config::fromSettings(['free_base_product' => $bad] + Fixtures::settings());
                self::fail('accepted "' . $bad . '"');
            } catch (ConfigException $e) {
                self::assertStringStartsWith('free_base_product:', $e->problems()[0]);
            }
        }
    }

    public function testCreditIsTheBasePriceForTheCycleNeverMoreThanTheLine(): void
    {
        $plan = new FreeBasePlan($this->repo, $this->module()->config);
        self::assertSame('255.00', $plan->credit(1, 'Monthly', '510.00'), 'a higher plan pays the difference');
        self::assertSame('255.00', $plan->credit(1, 'Monthly', '255.00'));
        self::assertSame('85.00', $plan->credit(1, 'Monthly', '85.00'), 'a cheaper plan is free, never a credit');
        self::assertSame('2805.00', $plan->credit(1, 'Annually', '5610.00'));
        self::assertNull($plan->credit(1, 'Quarterly', '765.00'), 'no price for the cycle');
        self::assertNull($plan->credit(3, 'Monthly', '15.00'), 'no price in the currency');
        self::assertSame('0.00', $plan->credit(1, 'Free Account', '0.00'), 'nothing billed, nothing to take off');
        $this->repo->prices['113:1']['Quarterly'] = '-1.00';
        self::assertNull($plan->credit(1, 'Quarterly', '765.00'), 'WHMCS marks a cycle not offered with -1');
        self::assertNull((new FreeBasePlan($this->repo, $this->module(['free_base_product' => ''])->config))->credit(1, 'Monthly', '255.00'), 'off');
    }

    public function testSpendCountsOnlyWhatTheAgencyPaysForItsFreeSite(): void
    {
        $this->onPremium2();
        $before = $this->module()->spend()->forClient(131)->monthlySpend;
        $this->repo->freeServices[131] = 1002;
        $report = $this->module()->spend()->forClient(131);
        self::assertSame(bcsub($before, '255.00', 2), $report->monthlySpend);
        $free = array_values(array_filter($report->services, static fn (array $s): bool => $s['id'] === 1002))[0];
        self::assertSame('255.00', $free['amount'], 'the amount billed for the site, less the free base plan');
        self::assertSame('255.00', $free['monthly']);
        self::assertSame($before, $this->module(['free_base_product' => ''])->spend()->forClient(131)->monthlySpend, 'the part switched off counts the full price');
    }

    public function testAHigherPlanPaysTheDifferenceAndTheDiscountIsOnWhatIsPaid(): void
    {
        $this->onPremium2();
        $this->repo->freeServices[131] = 1002;
        $outcome = $this->module()->discounter()->apply(9001, 'autogen', 'system');
        self::assertSame(DiscountOutcome::APPLIED, $outcome->status);
        $lines = $this->addedLines(9001);
        self::assertCount(2, $lines);
        // discount: 5% of 170 (a.example) + 255 (b.example less its free plan) + 85 (addon 51) = 510 -> 25.50
        self::assertSame('-25.50', $lines[0]['amount']);
        self::assertSame('Agency discount 5% on 3 qualifying items', $lines[0]['description']);
        self::assertSame('-255.00', $lines[1]['amount']);
        self::assertSame('Agency free base plan: b.example (sPremium-1)', $lines[1]['description']);
        self::assertSame(131, $lines[1]['relId']);
        self::assertSame(['25.50', '5.00', 3], [$outcome->amount, $outcome->percent, $outcome->countedLines], 'the outcome\'s totals are the discount\'s alone');
        self::assertCount(1, $outcome->lines);
        self::assertSame(['255.00', 'Agency free base plan: b.example (sPremium-1)'], [$outcome->freePlan['amount'] ?? null, $outcome->freePlan['description'] ?? null]);
        self::assertSame($lines[1]['id'], $outcome->freePlan['itemId'] ?? null);
        $records = $this->repo->invoiceRecordLines(9001);
        self::assertSame([0, 1], array_column($records, 'line'));
        self::assertSame(FreeBasePlan::RECORD_TIER, $records[1]['tierIndex']);
        self::assertSame('100.00', $records[1]['percent']);
        self::assertSame(['255.00', '255.00'], [$records[1]['base'], $records[1]['amount']]);
        $log = $this->repo->logEntries(131, 1)[0];
        self::assertSame('applied', $log['event']);
        self::assertSame('255.00', $log['detail']['freePlan']);
        self::assertStringContainsString('and the free base plan (ZAR 255.00)', LogEntry::sentence($log, [131 => ['name' => 'Agency One', 'currency' => 'ZAR']]));
    }

    public function testTheBasePlanItselfComesToNothingAndIsNotDiscounted(): void
    {
        $this->repo->services[1002]['amount'] = '255.00';
        $this->repo->invoiceItems[9001][1]['amount'] = '255.00';
        $this->repo->freeServices[131] = 1002;
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        $lines = $this->addedLines(9001);
        // discount: 5% of 170 + 85 = 12.75; b.example is not a qualifying line once its price is taken off
        self::assertSame(['-12.75', '-255.00'], array_column($lines, 'amount'));
        self::assertSame('Agency discount 5% on 2 qualifying items', $lines[0]['description']);
        $total = '0.00';
        foreach ($this->repo->invoiceItems(9001) as $item) {
            if (in_array($item['relId'], [1002], true) || $item['description'] === 'Agency free base plan: b.example (sPremium-1)') {
                $total = bcadd($total, $item['amount'], 2);
            }
        }
        self::assertSame('0.00', $total, 'the site and its free line add up to nothing');
    }

    public function testTheFreeLineNeedsNoTier(): void
    {
        $this->repo->freeServices[131] = 1002;
        // no tier at all for ZAR: only the free line
        $outcome = $this->module(['tiers' => '{"EUR":[{"above":0,"percent":5}]}'])->discounter()->apply(9001, 'autogen', 'system');
        self::assertSame(DiscountOutcome::APPLIED, $outcome->status);
        self::assertSame(['-255.00'], array_column($this->addedLines(9001), 'amount'));
        self::assertSame(['Agency free base plan: b.example (sPremium-1)'], array_column($this->addedLines(9001), 'description'));
        $log = $this->repo->logEntries(131, 1)[0];
        self::assertSame('applied', $log['event']);
        self::assertSame('no_tier', $log['detail']['discountSkipped']);
        self::assertSame('Free base plan of ZAR 255.00 added to invoice #9001 for Agency One.', LogEntry::sentence($log, [131 => ['name' => 'Agency One', 'currency' => 'ZAR']]));
    }

    public function testASuspendedSiteKeepsItsFreeLine(): void
    {
        $this->repo->services[1002]['status'] = 'Suspended';
        $this->repo->freeServices[131] = 1002;
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        // the suspended site does not count, so the discount is on 170 + 85 alone
        self::assertSame(['-12.75', '-255.00'], array_column($this->addedLines(9001), 'amount'));
        self::assertStringContainsString('<th class="agencydiscount-detail-label">Free base plan site</th><td>b.example (sPremium-1)</td>', Page::of($this->module())->render('m', ['action' => 'agency', 'id' => '131'], [], 'admin:1', ''), 'the detail page still names it');
    }

    public function testAPromotionOnTheSiteLeavesTheFreeLineWhatItDidNotTakeOff(): void
    {
        $this->repo->freeServices[131] = 1002;
        $this->repo->invoiceItems[9001][] = ['id' => 32, 'type' => 'PromoHosting', 'relId' => 1002, 'description' => 'Promotional Code: LAUNCH - R150.00 Off', 'amount' => '-150.00', 'taxed' => 0];
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        $free = array_values(array_filter($this->addedLines(9001), static fn (array $l): bool => str_starts_with($l['description'], 'Agency free')));
        self::assertSame(['-190.00'], array_column($free, 'amount'), '340 less the promotion\'s 150 is all that is left to make free');
    }

    public function testWithStackingOnTheDiscountIsOnWhatThePromotionAndTheFreeLineLeave(): void
    {
        $stacking = ['stack_with_promotions' => 'on'];
        $promotion = static fn (string $amount): array => ['id' => 32, 'type' => 'PromoHosting', 'relId' => 1002, 'description' => 'Promotional Code: LAUNCH', 'amount' => $amount, 'taxed' => 0];
        $this->repo->freeServices[131] = 1002;
        $pristine = clone $this->repo;

        // 340 less the promotion's 150 leaves 190, all of it free: nothing of the site is left to discount
        $this->repo->invoiceItems[9001][] = $promotion('-150.00');
        $outcome = $this->module($stacking)->discounter()->apply(9001, 'autogen', 'system');
        // discount: 5% of 170 (a.example) + 85 (addon 51) + 170 (f.example, which has a promotion of its own) = 21.25
        self::assertSame(['-21.25', '-190.00'], array_column($this->addedLines(9001), 'amount'));
        self::assertSame(['425.00', 3], [$outcome->base, $outcome->countedLines]);
        $site = '0.00';
        foreach ($this->repo->invoiceItems(9001) as $item) {
            if ($item['relId'] === 1002 || str_starts_with($item['description'], 'Agency free')) {
                $site = bcadd($site, $item['amount'], 2);
            }
        }
        self::assertSame('0.00', $site, 'the site, its promotion and its free line add up to nothing, never less');

        // 510 less the promotion's 100 less the base plan's 255 leaves 155 to discount
        $this->repo = clone $pristine;
        $this->onPremium2();
        $this->repo->invoiceItems[9001][] = $promotion('-100.00');
        $outcome = $this->module($stacking)->discounter()->apply(9001, 'autogen', 'system');
        // discount: 5% of 170 + 155 + 85 + 170 = 580 -> 29.00 (7.75 of it for the site, which comes to 147.25)
        self::assertSame(['-29.00', '-255.00'], array_column($this->addedLines(9001), 'amount'));
        self::assertSame('580.00', $outcome->base);
        self::assertSame('580.00', $this->repo->invoiceRecordLines(9001)[0]['base'], 'the record holds the base that was discounted');
        self::assertSame('580.00', $this->repo->logEntries(131, 1)[0]['detail']['base']);

        // no promotion: 510 less the base plan's 255, as with stacking off
        $this->repo = clone $pristine;
        $this->onPremium2();
        $outcome = $this->module($stacking)->discounter()->apply(9001, 'autogen', 'system');
        self::assertSame(['-34.00', '-255.00'], array_column($this->addedLines(9001), 'amount'));
        self::assertSame('680.00', $outcome->base);

        // a promotion that takes the site's whole line, or more: nothing is left to make free or to discount
        foreach (['-340.00', '-400.00'] as $whole) {
            $this->repo = clone $pristine;
            $this->repo->invoiceItems[9001][] = $promotion($whole);
            $outcome = $this->module($stacking)->discounter()->apply(9001, 'autogen', 'system');
            self::assertSame(['-21.25'], array_column($this->addedLines(9001), 'amount'), $whole);
            self::assertSame(['425.00', 3], [$outcome->base, $outcome->countedLines], $whole);
        }
    }

    public function testTheStartDateHoldsBackTheDiscountNotTheFreePlan(): void
    {
        $this->repo->freeServices[131] = 1002;
        $this->repo->agencies[131]['effectiveFrom'] = '2027-06-01';
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        self::assertSame(['-255.00'], array_column($this->addedLines(9001), 'amount'));
    }

    public function testTheFreeLineTakesTheTaxTreatmentOfTheSitesLine(): void
    {
        $this->repo->freeServices[131] = 1002;
        $this->repo->invoiceItems[9001][1]['taxed'] = 1;
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        $free = array_values(array_filter($this->addedLines(9001), static fn (array $l): bool => str_starts_with($l['description'], 'Agency free')))[0];
        self::assertSame(1, $free['taxed']);
    }

    public function testAYearlySiteGetsTheYearlyBasePrice(): void
    {
        // c.example: sLegacy-1 yearly at R1,020, below Premium 1's R2,805 a year, so it is free
        $this->repo->freeServices[131] = 1003;
        $this->repo->invoices[9005] = ['id' => 9005, 'clientId' => 131, 'status' => 'Unpaid', 'dueDate' => '2026-11-03'];
        $this->repo->invoiceItems[9005] = [['id' => 40, 'type' => 'Hosting', 'relId' => 1003, 'description' => 'sLegacy-1 - c.example', 'amount' => '1020.00', 'taxed' => 0]];
        $outcome = $this->module()->discounter()->apply(9005, 'autogen', 'system');
        self::assertSame(DiscountOutcome::APPLIED, $outcome->status);
        self::assertSame(['-1020.00'], array_column($this->addedLines(9005), 'amount'));
    }

    public function testExtraDiskAndOtherItemsAreNeverTakenOff(): void
    {
        $this->repo->freeServices[131] = 1002;
        $this->repo->invoiceItems[9001][] = ['id' => 30, 'type' => 'Item', 'relId' => 0, 'description' => 'sPremium-1 - b.example Total Disk Usage = 31.6 GB - Overage Charge = 6.6 GB @ 10/GB', 'amount' => '66.00', 'taxed' => 0];
        $this->repo->invoiceItems[9001][] = ['id' => 31, 'type' => 'Upgrade', 'relId' => 1002, 'description' => 'Upgrade sPremium-1 to sPremium-2', 'amount' => '120.00', 'taxed' => 0];
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        $free = array_values(array_filter($this->addedLines(9001), static fn (array $l): bool => str_starts_with($l['description'], 'Agency free')));
        self::assertSame(['-255.00'], array_column($free, 'amount'), 'only the site\'s own hosting line, once');
    }

    public function testNothingForAFreeAccountServiceOrAnotherClientsInvoice(): void
    {
        $this->repo->services[1002]['billingCycle'] = 'Free Account';
        $this->repo->services[1002]['amount'] = '0.00';
        $this->repo->invoiceItems[9001][1]['amount'] = '0.00';
        $this->repo->freeServices[131] = 1002;
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        self::assertSame(['Agency discount 5% on 2 qualifying items'], array_column($this->addedLines(9001), 'description'));

        // client 404 chose a site of its own; 131's invoice is not touched by that choice
        $this->repo->freeServices = [404 => 1001];
        $this->repo->invoiceRecords = [];
        $this->repo->invoiceItems[9001] = array_values(array_filter($this->repo->invoiceItems[9001], static fn (array $i): bool => $i['type'] !== 'AgencyDiscount'));
        $this->repo->invoiceItems[9001][1]['amount'] = '340.00';
        $this->repo->services[1002]['billingCycle'] = 'Monthly';
        $this->repo->services[1002]['amount'] = '340.00';
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        self::assertCount(1, $this->addedLines(9001));
    }

    public function testNoPriceForTheCycleIsLoggedAndTheSiteBillsInFull(): void
    {
        $this->repo->services[1002]['billingCycle'] = 'Quarterly';
        $this->repo->freeServices[131] = 1002;
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        self::assertCount(1, $this->addedLines(9001), 'the discount only');
        $events = array_column($this->repo->logEntries(131, 5), 'event');
        self::assertContains('free_plan_no_price', $events);
        $entry = array_values(array_filter($this->repo->logEntries(131, 5), static fn (array $e): bool => $e['event'] === 'free_plan_no_price'))[0];
        self::assertSame('Invoice #9001 for Agency One: the free base plan has no Quarterly price in ZAR, so b.example was billed in full.', LogEntry::sentence($entry, [131 => ['name' => 'Agency One', 'currency' => 'ZAR']]));
    }

    public function testDryRunWritesNoLineAndAnInvoiceIsHandledOnce(): void
    {
        $this->repo->freeServices[131] = 1002;
        $dry = $this->module(['dry_run' => 'on'])->discounter()->apply(9001, 'autogen', 'system');
        self::assertSame(DiscountOutcome::DRY_RUN, $dry->status);
        self::assertSame([], $this->addedLines(9001));

        $this->repo->invoiceRecords = [];
        $this->module()->discounter()->apply(9001, 'autogen', 'system');
        $again = $this->module()->discounter()->apply(9001, 'retry', 'admin:1');
        self::assertSame('already_processed', $again->reason);
        self::assertCount(2, $this->addedLines(9001));
    }

    public function testAnUnapprovedClientGetsNothing(): void
    {
        $this->repo->agencies[131]['approved'] = false;
        $this->repo->freeServices[131] = 1002;
        self::assertSame('not_approved', $this->module()->discounter()->apply(9001, 'autogen', 'system')->reason);
        self::assertSame([], $this->addedLines(9001));
    }

    public function testTheProfileChoosesOneOfTheAgencysOwnSites(): void
    {
        $tab = new ProfileTab($this->module());
        $html = $tab->fields(131)['Agency discount'];
        self::assertStringContainsString('name="' . ProfileTab::FIELD_FREE_SERVICE . '"', $html);
        self::assertStringContainsString('<option value="1002">b.example (sPremium-1)</option>', $html);
        self::assertStringNotContainsString('value="4001"', $html, 'another client\'s site is not offered');
        self::assertStringNotContainsString('value="1005"', $html, 'a product that does not count is not offered');
        $this->repo->services[1006]['status'] = 'Pending';
        self::assertStringNotContainsString('value="1006"', $tab->fields(131)['Agency discount'], 'a pending new order is not offered');
        $this->repo->services[1006]['status'] = 'Active';

        $request = ['agencydiscount_present' => '1', 'agencydiscount_approved' => '1', 'agencydiscount_note' => '', ProfileTab::FIELD_FREE_SERVICE => '1002'];
        $tab->save(131, $request, 'admin:1');
        self::assertSame(1002, $this->repo->freeBaseService(131));
        self::assertSame('2026-12-25 02:00:00', $this->repo->agency(131)['calculatedAt'] ?? null, 'the stored spend and tier follow the choice');
        self::assertStringContainsString('<option value="1002" selected>', $tab->fields(131)['Agency discount']);
        $entry = $this->lastEntry(131, 'free_plan_changed');
        self::assertSame('Free base plan site for Agency One set to b.example (service 1002) by admin:1.', LogEntry::sentence($entry, [131 => ['name' => 'Agency One', 'currency' => 'ZAR']]));

        $tab->save(131, [ProfileTab::FIELD_FREE_SERVICE => '4001'] + $request, 'admin:1');
        self::assertSame(1002, $this->repo->freeBaseService(131), 'another client\'s service is refused');
        $tab->save(131, [ProfileTab::FIELD_FREE_SERVICE => ['1001']] + $request, 'admin:1');
        self::assertSame(1002, $this->repo->freeBaseService(131), 'a posted list changes nothing');
        self::assertCount(1, $this->repo->logEntries(131, 10, 0, 'free_plan_changed'));

        $tab->save(131, [ProfileTab::FIELD_FREE_SERVICE => ''] + $request, 'admin:1');
        self::assertNull($this->repo->freeBaseService(131));
        self::assertSame('Free base plan site for Agency One cleared by admin:1.', LogEntry::sentence($this->lastEntry(131, 'free_plan_changed'), [131 => ['name' => 'Agency One', 'currency' => 'ZAR']]));
    }

    public function testTheChosenSiteIsShownOnTheAdminPagesAndTheClientArea(): void
    {
        $this->repo->freeServices[131] = 1002;
        $module = $this->module();
        $page = Page::of($module);
        self::assertStringContainsString('<br><small class="text-muted">Free base plan: b.example (sPremium-1)</small>', $page->render('m', [], [], 'admin:1', ''));
        $module->discounter()->apply(9001, 'autogen', 'system');
        $detail = $page->render('m', ['action' => 'agency', 'id' => '131'], [], 'admin:1', '');
        self::assertStringContainsString('<th class="agencydiscount-detail-label">Free base plan site</th><td>b.example (sPremium-1)</td>', $detail);
        self::assertStringContainsString('<td>Free base plan</td><td></td><td>ZAR 255.00</td><td>ZAR 255.00</td>', $detail, 'the free line\'s record');
        $vars = PageData::build($module, 131);
        self::assertSame('b.example (sPremium-1)', $vars['freeSite']);
        self::assertStringContainsString('<dt class="col-sm-6">Free base plan site</dt><dd class="col-sm-6">b.example (sPremium-1)</dd>', ClientAreaTemplate::render($vars));

        $this->repo->freeServices = [];
        self::assertStringNotContainsString('Free base plan site', ClientAreaTemplate::render(PageData::build($module, 131)));
        self::assertStringNotContainsString('Free base plan site', Page::of($this->module(['free_base_product' => '']))->render('m', ['action' => 'agency', 'id' => '131'], [], 'admin:1', ''), 'no row while the part is off');
    }

    public function testTheProfileHasNoChoiceWhileThePartIsOff(): void
    {
        $tab = new ProfileTab($this->module(['free_base_product' => '']));
        self::assertStringNotContainsString(ProfileTab::FIELD_FREE_SERVICE, $tab->fields(131)['Agency discount']);
    }

    public function testTheSettingsFormCarriesTheBaseProduct(): void
    {
        $form = SettingsForm::fromConfig($this->module()->config);
        self::assertSame('113', $form->toSettings()['free_base_product']);
        self::assertSame('113', SettingsForm::fromPost(['free_base_product' => '113'])->toSettings()['free_base_product']);
        self::assertSame('', SettingsForm::fromPost(['free_base_product' => ''])->toSettings()['free_base_product']);
        self::assertSame('113', SettingsForm::fromPost([], ['free_base_product' => '113'])->toSettings()['free_base_product'], 'a post without the field keeps the stored value');
        self::assertSame('', SettingsForm::fromPost(['free_base_product' => ''], ['free_base_product' => '113'])->toSettings()['free_base_product'], 'an empty value is still off');
        foreach (['abc', '0'] as $bad) {
            try {
                SettingsForm::fromPost(['free_base_product' => $bad] + ['description' => 'x'])->validate(true, Fixtures::settings());
                self::fail('accepted "' . $bad . '"');
            } catch (ConfigException $e) {
                self::assertStringStartsWith('free_base_product: "' . $bad . '"', implode("\n", preg_grep('/^free_base_product:/', $e->problems()) ?: []));
            }
        }
        self::assertSame('113', SettingsForm::fromSettings(['free_base_product' => '113'])->toSettings()['free_base_product']);
        self::assertContains('free_base_product', SettingsForm::KEYS);
        $html = Page::of($this->module())->render('m', ['action' => 'settings'], [], 'admin:1', '');
        self::assertMatchesRegularExpression('#<select id="agencydiscount-free-base" name="free_base_product" class="form-control"><option value="">None \(off\)</option>.*<option value="113" selected>sPremium-1 \([^)]+\)</option>#', $html);
    }

    public function testTheChoiceHasItsOwnTableWhichTheUpgradeAdds(): void
    {
        self::assertContains('mod_agencydiscount_free_plans', Schema::TABLES);
        $steps = Schema::upgradeSteps('0.3.0');
        self::assertCount(1, $steps);
        self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS mod_agencydiscount_free_plans', $steps[0]['statements'][0]);
        self::assertSame(['column', 'mod_agencydiscount_free_plans', 'service_id'], $steps[0]['unless']);
        self::assertSame('0.4.0', Module::VERSION);
    }
}
