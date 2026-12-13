<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace AgencyDiscount;

/**
 * The agency's one free base plan. Each approved agency may choose one of its sites;
 * that site bills at its own plan's price like any service, and its invoices carry a line taking the
 * base plan's price for the same billing period off its hosting line, never more than that line. A
 * higher plan therefore pays the difference; add-ons, extra disk and upgrade orders are untouched.
 * The part is off while no base plan product is set. Kept apart from the percentage discount: the
 * discount and the spend only see what the agency pays for the site.
 */
final class FreeBasePlan
{
    /** The tier index stored on the invoice record of a free base plan line (no real tier is negative). */
    public const RECORD_TIER = -1;
    public const RECORD_PERCENT = '100.00';

    public function __construct(private readonly Repository $repo, private readonly Config $config)
    {
    }

    public function isOn(): bool
    {
        return $this->config->freeBaseProductId !== null;
    }

    /** The client's chosen site, or null when none is chosen or the part is off. */
    public function serviceId(int $clientId): ?int
    {
        return $this->isOn() ? $this->repo->freeBaseService($clientId) : null;
    }

    /**
     * What comes off a billed amount of the site: the base plan's price for the cycle, at most the
     * amount. '0.00' when nothing is billed; null when the part is off or the base plan has no price
     * for that cycle and currency (the caller says so; the site then bills in full).
     */
    public function credit(int $currencyId, string $billingCycle, string $amount): ?string
    {
        $product = $this->config->freeBaseProductId;
        if ($product === null) {
            return null;
        }
        if (!Money::isPositive($amount)) {
            return '0.00';
        }
        $price = $this->repo->productPrice($product, $currencyId, $billingCycle);
        if ($price === null) {
            return null;
        }
        return bccomp($price, $amount, 2) < 0 ? bcadd($price, '0', 2) : bcadd($amount, '0', 2);
    }

    /**
     * The client's chosen site as WHMCS has it, whatever its status (a suspended site keeps its free
     * line), or null when none is chosen, the part is off or the service is no longer the client's.
     *
     * @return array{id:int, productId:int, groupId:int, productName:string, domain:string, amount:string, billingCycle:string, status:string, nextInvoiceDate:?string, promoId:int}|null
     */
    public function service(int $clientId): ?array
    {
        $id = $this->serviceId($clientId);
        foreach ($id === null ? [] : $this->repo->services($clientId) as $service) {
            if ($service['id'] === $id) {
                return $service;
            }
        }
        return null;
    }

    /**
     * The client's chosen site as "domain (product)" for the admin pages and the client area,
     * "service N" when the service is no longer the client's, or null when none is chosen or the
     * part is off.
     */
    public function siteLabel(int $clientId): ?string
    {
        $id = $this->serviceId($clientId);
        if ($id === null) {
            return null;
        }
        $service = $this->service($clientId);
        return $service === null ? 'service ' . $id : ($service['domain'] === '' ? 'service ' . $id : $service['domain']) . ' (' . $service['productName'] . ')';
    }

    public static function description(string $domain, string $productName): string
    {
        return 'Agency free base plan: ' . ($domain === '' ? 'service' : $domain) . ' (' . $productName . ')';
    }
}
