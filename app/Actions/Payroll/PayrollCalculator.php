<?php

namespace App\Actions\Payroll;

use App\Enums\PayBasis;

/**
 * @phpstan-type PayItem array{type: string, label: string, sen: int, reason?: string|null}
 * @phpstan-type StatutoryReview array{basis: 'verified'|'not_applicable', sen: int, reason: string|null, actor_id: int, reviewed_at: string, stale?: bool, carried_from?: array{run_id: int, month: string}}
 * @phpstan-type PayInputs array{code: string, name: string, salary_sen: int, pay_basis?: 'monthly'|'daily'|'hourly', work_units?: int|null, starts_on: string, ends_on: string|null, recurring: list<PayItem>, partial_month: bool, proration: array{sen: int, reason: string}|null, adjustments: list<PayItem>, statutory: array<string, StatutoryReview>}
 * @phpstan-type PayLine array{key: string, label: string, bucket: 'earnings'|'reimbursements'|'deductions'|'contributions', sen: int, reason: string|null, detail?: string}
 * @phpstan-type PayResult array{earnings: int, reimbursements: int, deductions: int, contributions: int, basic: int|null, additions: int, net: int|null, estimated: bool, items: list<PayLine>, issues: list<string>, method: string}
 */
class PayrollCalculator
{
    public const VERSION = 'MYR-sen-v1';

    public const STATUTORY = [
        'epf_employee' => 'EPF employee',
        'epf_employer' => 'EPF employer',
        'socso_employee' => 'SOCSO employee',
        'socso_employer' => 'SOCSO employer',
        'eis_employee' => 'EIS employee',
        'eis_employer' => 'EIS employer',
    ];

    public const OPTIONAL_STATUTORY = [
        'pcb_employee' => 'PCB / MTD',
        'skbbk_employee' => 'SKBBK (LINDUNG 24 Jam)',
    ];

    public const ADJUSTMENTS = [
        'bonus' => 'Bonus',
        'overtime' => 'Overtime',
        'unpaid_leave' => 'Unpaid leave',
        'reimbursement' => 'Reimbursement',
        'addition' => 'Other addition',
        'deduction' => 'Other deduction',
    ];

    public const MONEY = 'regex:/\A[0-9]{1,7}(?:\.[0-9]{1,2})?\z/';

    public static function sen(string $amount): int
    {
        [$ringgit, $fraction] = array_pad(explode('.', $amount), 2, '');

        return ((int) $ringgit * 100) + (int) str_pad($fraction, 2, '0');
    }

    public static function decimal(int $sen): string
    {
        return ($sen < 0 ? '-' : '').intdiv(abs($sen), 100).'.'.str_pad((string) (abs($sen) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** @param PayInputs $inputs */
    public static function payBasis(array $inputs): PayBasis
    {
        return PayBasis::from($inputs['pay_basis'] ?? 'monthly');
    }

    /** @param PayInputs $inputs */
    public static function needsWorkTotals(array $inputs): bool
    {
        return self::payBasis($inputs) !== PayBasis::Monthly && ($inputs['work_units'] ?? null) === null;
    }

    /**
     * @param  PayInputs  $inputs
     * @return PayResult
     */
    public function calculate(array $inputs): array
    {
        $issues = [];
        $items = [];
        $payBasis = self::payBasis($inputs);
        $workUnits = $inputs['work_units'] ?? null;
        $rate = $inputs['salary_sen'];
        $basic = $rate;
        $prorated = $payBasis === PayBasis::Monthly && $inputs['partial_month'];

        if ($prorated) {
            $basic = $inputs['proration']['sen'] ?? null;

            if ($basic === null) {
                $issues[] = 'Review prorated basic pay';
            }
        }

        if ($payBasis !== PayBasis::Monthly) {
            $unitsPerRate = $payBasis === PayBasis::Daily ? 100 : 60;
            $basic = $workUnits === null ? null : intdiv($rate * $workUnits + intdiv($unitsPerRate, 2), $unitsPerRate);

            if ($workUnits === null) {
                $issues[] = $payBasis === PayBasis::Daily ? 'Enter days worked' : 'Enter hours worked';
            }
        }

        if ($basic !== null) {
            $line = $this->item('basic', $prorated ? 'Prorated basic pay' : 'Basic pay', 'earnings', $basic, $prorated ? $inputs['proration']['reason'] ?? null : null);

            if ($payBasis !== PayBasis::Monthly && $workUnits !== null) {
                $line['detail'] = $payBasis === PayBasis::Daily
                    ? rtrim(rtrim(self::decimal($workUnits), '0'), '.').' days × RM'.self::decimal($rate).'/day'
                    : sprintf('%dh %02dm × RM%s/hour', intdiv($workUnits, 60), $workUnits % 60, self::decimal($rate));
            }

            $items[] = $line;
        }

        foreach (['recurring', 'adjustments'] as $source) {
            foreach ($inputs[$source] as $adjustment) {
                $type = $adjustment['type'];
                $bucket = match ($type) {
                    'unpaid_leave', 'deduction' => 'deductions',
                    'reimbursement' => 'reimbursements',
                    default => 'earnings',
                };
                $label = $adjustment['label'] ?: self::ADJUSTMENTS[$type];
                $items[] = $this->item($source.':'.$type.':'.$label, $label, $bucket, $adjustment['sen'], $adjustment['reason'] ?? null);
            }
        }

        $missingStatutory = [];
        $staleStatutory = [];

        foreach (self::STATUTORY + self::OPTIONAL_STATUTORY as $key => $label) {
            $review = $inputs['statutory'][$key] ?? null;
            if (isset(self::OPTIONAL_STATUTORY[$key]) && ($review['basis'] ?? null) !== 'verified') {
                continue;
            }

            if ($review === null) {
                $missingStatutory[] = $label;

                continue;
            }

            if (! empty($review['stale'])) {
                $staleStatutory[] = $label;
            }

            $basis = match (true) {
                $review['basis'] === 'not_applicable' => 'Not applicable',
                isset($review['carried_from']) => 'Carried forward',
                default => 'Manually verified',
            };
            $reason = filled($review['reason']) ? $basis.' · '.$review['reason'] : $basis;
            $items[] = $this->item($key, $label, str_ends_with($key, '_employer') ? 'contributions' : 'deductions', $review['sen'], $reason);
        }

        if ($missingStatutory !== [] && ($payBasis === PayBasis::Monthly || $workUnits !== null)) {
            $issues[] = 'Verify '.implode(', ', $missingStatutory);
        }

        $totals = ['earnings' => 0, 'reimbursements' => 0, 'deductions' => 0, 'contributions' => 0];

        foreach ($items as $item) {
            $totals[$item['bucket']] += $item['sen'];
        }

        $net = $issues === [] ? $totals['earnings'] + $totals['reimbursements'] - $totals['deductions'] : null;

        if ($staleStatutory !== []) {
            $issues[] = 'Reverify '.implode(', ', $staleStatutory).' after the pay change';
        }

        if ($net !== null && $net < 0) {
            $issues[] = 'Net pay is negative';
        }

        return [
            ...$totals,
            'basic' => $basic,
            'additions' => $totals['earnings'] - ($basic ?? 0),
            'net' => $net,
            'estimated' => $net !== null && $staleStatutory !== [],
            'items' => $items,
            'issues' => $issues,
            'method' => $payBasis === PayBasis::Monthly ? self::VERSION : 'MYR-sen-v2',
        ];
    }

    /**
     * @param  PayResult  $current
     * @param  PayResult|null  $previous
     * @return list<string>
     */
    public function changes(array $current, ?array $previous): array
    {
        if ($previous === null) {
            return [];
        }

        $groups = [];

        foreach ([$current['items'], $previous['items']] as $index => $items) {
            foreach ($items as $item) {
                $key = $item['key'];
                $groups[$key] ??= ['label' => $item['label'], 'bucket' => $item['bucket'], 'current' => 0, 'previous' => 0];
                $groups[$key][$index === 0 ? 'current' : 'previous'] += $item['sen'];
            }
        }

        $changes = [];

        foreach ($groups as $key => $group) {
            $difference = $group['current'] - $group['previous'];

            if ($difference === 0) {
                continue;
            }

            $label = str_starts_with($key, 'adjustments:') ? 'one-off '.$group['label'] : $group['label'];
            $verb = match (true) {
                $group['previous'] === 0 => 'added',
                $group['current'] === 0 => 'removed',
                $difference > 0 => 'increased',
                default => 'decreased',
            };

            $changes[] = 'RM'.self::decimal(abs($difference)).' '.$label.' '.$verb.' this month'
                .($group['bucket'] === 'contributions' ? ' (employer contribution)' : '').'.';
        }

        return $changes;
    }

    /**
     * @param  'earnings'|'reimbursements'|'deductions'|'contributions'  $bucket
     * @return PayLine
     */
    private function item(string $key, string $label, string $bucket, int $sen, ?string $reason): array
    {
        return ['key' => $key, 'label' => $label, 'bucket' => $bucket, 'sen' => $sen, 'reason' => $reason];
    }
}
