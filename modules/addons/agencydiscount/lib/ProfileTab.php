<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace AgencyDiscount;

use AgencyDiscount\Admin\Html;
use AgencyDiscount\Admin\Page;

/**
 * The "Agency discount" field on the admin client profile: approval (with who approved and when),
 * note, start date, the free base plan site (while that part is on) and a one-line summary of the
 * stored spend and tier. The live figures are on the
 * summary card of the same client record and on the agency detail page. The field names are part
 * of the saved form and must not change.
 *
 * @phpstan-import-type AgencyRow from Repository
 * @phpstan-import-type ServiceItem from SpendReport
 */
final class ProfileTab
{
    public const LABEL = 'Agency discount';
    public const FIELD_PRESENT = 'agencydiscount_present';
    public const FIELD_APPROVED = 'agencydiscount_approved';
    public const FIELD_NOTE = 'agencydiscount_note';
    public const FIELD_EFFECTIVE_FROM = 'agencydiscount_effective_from';
    public const FIELD_FREE_SERVICE = 'agencydiscount_free_service';
    private const NOTE_MAX = 255;

    public function __construct(private readonly Module $module)
    {
    }

    /** @return array<string,string> one entry: 'Agency discount' => html */
    public function fields(int $clientId): array
    {
        $row = $this->module->repo->agency($clientId);
        $approved = $row !== null && $row['approved'];

        $approvedBy = '';
        if ($approved && ($row['approvedBy'] !== '' || $row['approvedAt'] !== null)) {
            $approvedBy = '<div class="text-muted small">' . Html::e(sprintf(Page::lang('profile_approved_by'), $row['approvedBy'] === '' ? 'admin' : $row['approvedBy'], $row['approvedAt'] ?? '?')) . '</div>';
        }
        $fields = '<input type="hidden" name="' . self::FIELD_PRESENT . '" value="1">'
            . '<label class="checkbox-inline"><input type="checkbox" name="' . self::FIELD_APPROVED . '" value="1"'
            . ($approved ? ' checked' : '') . '> ' . Html::e(Page::lang('profile_approved')) . '</label>' . $approvedBy
            . '<div>' . Html::e(Page::lang('profile_note')) . ' <input type="text" name="' . self::FIELD_NOTE . '" class="form-control input-300" maxlength="' . self::NOTE_MAX . '" value="'
            . Html::e($row['note'] ?? '') . '"></div>'
            . '<div>' . Html::e(Page::lang('profile_starts')) . ' <input type="date" name="' . self::FIELD_EFFECTIVE_FROM . '" class="form-control input-150" value="'
            . Html::e($row['effectiveFrom'] ?? '') . '"><div class="text-muted small">' . Html::e(Page::lang('profile_starts_help')) . '</div></div>'
            . $this->freeServiceField($clientId)
            . '<div class="text-muted">' . Html::e(self::summary($row)) . '</div>';

        return [self::LABEL => $fields];
    }

    /** @param array<string,mixed> $request the submitted profile form */
    public function save(int $clientId, array $request, string $actor): void
    {
        if (($request[self::FIELD_PRESENT] ?? null) !== '1') {
            return;
        }
        $approved = ($request[self::FIELD_APPROVED] ?? '') === '1';
        $note = self::truncate(trim(self::str($request[self::FIELD_NOTE] ?? '')));
        $now = $this->module->clock->now()->format('Y-m-d H:i:s');
        $this->saveFreeService($clientId, $request, $actor, $now);

        $existing = $this->module->repo->agency($clientId);
        $row = $existing ?? self::blank($clientId, $now);

        $effectiveFrom = $row['effectiveFrom'];
        if (array_key_exists(self::FIELD_EFFECTIVE_FROM, $request)) {
            $raw = trim(self::str($request[self::FIELD_EFFECTIVE_FROM]));
            if ($raw === '') {
                $effectiveFrom = null;
            } elseif (self::isDate($raw)) {
                $effectiveFrom = $raw;
            } else {
                $this->log($clientId, 'effective_from_invalid', ['value' => substr($raw, 0, 32)], $actor, $now);
            }
        }

        $wasApproved = $row['approved'];
        $noteChanged = $note !== $row['note'];
        $effectiveChanged = $effectiveFrom !== $row['effectiveFrom'];
        if ($approved === $wasApproved && !$noteChanged && !$effectiveChanged) {
            return;
        }

        $previous = $row;
        $row['approved'] = $approved;
        $row['note'] = $note;
        $row['effectiveFrom'] = $effectiveFrom;
        $row['updatedAt'] = $now;
        if ($approved && !$wasApproved) {
            $row['approvedBy'] = $actor;
            $row['approvedAt'] = $now;
        }
        // Only the approval columns: a recalculation that landed while the form was open keeps its figures.
        $this->module->repo->saveApproval($clientId, [
            'approved' => $row['approved'],
            'note' => $row['note'],
            'approvedBy' => $row['approvedBy'],
            'approvedAt' => $row['approvedAt'],
            'effectiveFrom' => $row['effectiveFrom'],
            'updatedAt' => $row['updatedAt'],
        ]);

        if ($approved && !$wasApproved) {
            $this->log($clientId, 'approved', ['note' => $note], $actor, $now);
            $this->activity(sprintf('Agency Discount: client %d approved as agency', $clientId), $clientId);
        } elseif (!$approved && $wasApproved) {
            $this->log($clientId, 'revoked', ['note' => $note], $actor, $now);
            $this->activity(sprintf('Agency Discount: client %d agency approval revoked', $clientId), $clientId);
        }
        if ($noteChanged && !($approved && !$wasApproved)) {
            $this->log($clientId, 'note_changed', ['from' => $previous['note'], 'to' => $note], $actor, $now);
        }
        if ($effectiveChanged) {
            $this->log($clientId, 'effective_from_changed', ['from' => $previous['effectiveFrom'], 'to' => $effectiveFrom], $actor, $now);
        }

        if ($approved && !$wasApproved) {
            $this->module->recalculator()->recalculate($clientId, $actor);
        }
    }

    /** The free base plan site select: one of the client's counted sites, or none. '' while the part is off. */
    private function freeServiceField(int $clientId): string
    {
        $plan = $this->module->freeBasePlan();
        if (!$plan->isOn()) {
            return '';
        }
        $chosen = $plan->serviceId($clientId);
        $options = '<option value="">' . Html::e(Page::lang('profile_free_none')) . '</option>';
        $listed = false;
        foreach ($this->freeServiceChoices($clientId) as $id => $service) {
            $options .= '<option value="' . $id . '"' . ($id === $chosen ? ' selected' : '') . '>' . Html::e(self::siteName($service) . ' (' . $service['name'] . ')') . '</option>';
            $listed = $listed || $id === $chosen;
        }
        if ($chosen !== null && !$listed) {
            // Kept selected, so saving the profile does not clear a choice whose service no longer counts.
            $options .= '<option value="' . $chosen . '" selected>' . Html::e(sprintf(Page::lang('profile_free_unlisted'), $chosen)) . '</option>';
        }
        return '<div>' . Html::e(Page::lang('profile_free')) . ' <select name="' . self::FIELD_FREE_SERVICE . '" class="form-control select-inline">' . $options . '</select>'
            . '<div class="text-muted small">' . Html::e(Page::lang('profile_free_help')) . '</div></div>';
    }

    /**
     * Stores a changed free base plan site. Only one of the client's own counted sites, or none, is
     * taken; any other value changes nothing.
     *
     * @param array<string,mixed> $request
     */
    private function saveFreeService(int $clientId, array $request, string $actor, string $now): void
    {
        $plan = $this->module->freeBasePlan();
        if (!$plan->isOn() || !is_scalar($request[self::FIELD_FREE_SERVICE] ?? null)) {
            return;
        }
        $raw = trim(self::str($request[self::FIELD_FREE_SERVICE]));
        $current = $plan->serviceId($clientId);
        $choices = $this->freeServiceChoices($clientId);
        $chosen = preg_match('/^\d{1,9}$/', $raw) === 1 ? (int) $raw : null;
        if ($chosen === $current || ($raw !== '' && ($chosen === null || !isset($choices[$chosen])))) {
            return;
        }
        $this->module->repo->saveFreeBaseService($clientId, $chosen, $now);
        $this->log($clientId, 'free_plan_changed', ['from' => $current, 'to' => $chosen, 'domain' => $chosen === null ? null : self::siteName($choices[$chosen])], $actor, $now);
        if ($this->module->repo->agency($clientId)['approved'] ?? false) {
            $this->module->recalculator()->recalculate($clientId, $actor); // the stored spend and tier follow the new choice
        }
    }

    /**
     * The client's sites that can be its free base plan site: its counted services, as the discount
     * sees them. A pending new order is left out: its first invoice is made with the order, and may
     * be for part of a period.
     *
     * @return array<int, ServiceItem>
     */
    private function freeServiceChoices(int $clientId): array
    {
        try {
            $report = $this->module->spend()->forClient($clientId);
        } catch (ClientNotFound) {
            return [];
        }
        $choices = [];
        foreach ($report->services as $service) {
            $choices[$service['id']] = $service;
        }
        return $choices;
    }

    /** @param ServiceItem $service */
    private static function siteName(array $service): string
    {
        return $service['domain'] === '' ? 'service ' . $service['id'] : $service['domain'];
    }

    /** @param AgencyRow|null $row */
    private static function summary(?array $row): string
    {
        if ($row === null || !$row['approved']) {
            return 'Not an approved agency';
        }
        if ($row['calculatedAt'] === null) {
            $summary = 'Not calculated yet';
        } else {
            $tier = $row['tierIndex'] === null
                ? 'no tier'
                : 'tier ' . $row['tierIndex'] . ' (' . Money::formatPercent($row['tierPercent'] ?? '0') . '%)';
            $summary = sprintf(
                'Qualifying monthly spend %s %s, %s, %d items, recalculated %s',
                $row['currency'],
                $row['spend'],
                $tier,
                $row['countedServices'] + $row['countedAddons'],
                $row['calculatedAt'],
            );
        }
        if ($row['effectiveFrom'] !== null) {
            $summary .= ', starts ' . $row['effectiveFrom'];
        }
        return $summary;
    }

    /** @return AgencyRow */
    private static function blank(int $clientId, string $now): array
    {
        return [
            'clientId' => $clientId,
            'approved' => false,
            'note' => '',
            'approvedBy' => '',
            'approvedAt' => null,
            'effectiveFrom' => null,
            'currency' => '',
            'spend' => '0.00',
            'tierIndex' => null,
            'tierPercent' => null,
            'countedServices' => 0,
            'countedAddons' => 0,
            'calculatedAt' => null,
            'updatedAt' => $now,
        ];
    }

    private static function isDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    /** First NOTE_MAX characters (not bytes) without needing mbstring; invalid UTF-8 becomes ''. */
    private static function truncate(string $value): string
    {
        return preg_match('/^.{0,' . self::NOTE_MAX . '}/us', $value, $m) === 1 ? $m[0] : '';
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @param array<string,mixed> $detail */
    private function log(int $clientId, string $event, array $detail, string $actor, string $now): void
    {
        $this->module->repo->log([
            'clientId' => $clientId,
            'invoiceId' => null,
            'event' => $event,
            'detail' => $detail,
            'actor' => $actor,
            'createdAt' => $now,
        ]);
    }

    private function activity(string $message, int $clientId): void
    {
        if ($this->module->config->activityLog) {
            $this->module->activity->log($message, $clientId);
        }
    }
}
