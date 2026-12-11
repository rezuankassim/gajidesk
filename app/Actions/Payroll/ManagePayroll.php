<?php

namespace App\Actions\Payroll;

use App\Enums\PayBasis;
use App\Models\PayrollEmployer;
use App\Models\PayrollRow;
use App\Models\PayrollRun;
use App\Models\Team;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-import-type PayInputs from PayrollCalculator
 * @phpstan-import-type StatutoryReview from PayrollCalculator
 * @phpstan-import-type PayrollComparison from PayrollRun
 *
 * @phpstan-type WorkTotal array{row_id: int|numeric-string, days?: string|null, hours?: int|numeric-string|null, minutes?: int|numeric-string|null}
 */
class ManagePayroll
{
    public function __construct(private PayrollCalculator $calculator) {}

    /**
     * @template T
     *
     * @param  Closure(PayrollEmployer): T  $operation
     * @return T
     */
    public function locked(Team $team, Closure $operation): mixed
    {
        return DB::transaction(function () use ($team, $operation) {
            $employer = $team->payrollEmployer()->lockForUpdate()->firstOrFail();

            return $operation($employer);
        }, 3);
    }

    public function create(Team $team, string $period): PayrollRun
    {
        return $this->locked($team, function (PayrollEmployer $employer) use ($period): PayrollRun {
            $run = $employer->runs()->firstOrCreate(['period' => $period]);

            if (! $run->wasRecentlyCreated) {
                return $run;
            }

            $end = Carbon::parse($period)->endOfMonth()->toDateString();
            $employees = $employer->employees()->where('starts_on', '<=', $end)
                ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $period))
                ->orderBy('id')->get();

            if ($employees->isEmpty()) {
                throw ValidationException::withMessages(['month' => 'No employees were active in this month. Check the employment dates in the directory.']);
            }

            $prior = $this->previousFinalisedRun($run);
            $priorRows = $prior?->rows->keyBy('payroll_employee_id');

            foreach ($employees as $employee) {
                $inputs = [
                    ...$employee->only(['code', 'name', 'salary_sen', 'starts_on', 'ends_on', 'recurring']),
                    'pay_basis' => $employee->pay_basis->value,
                    'work_units' => null,
                    'partial_month' => $employee->starts_on > $period || ($employee->ends_on !== null && $employee->ends_on < $end),
                    'proration' => null,
                    'adjustments' => [],
                    'statutory' => [],
                ];

                if ($prior !== null && ($sourceRow = $priorRows?->get($employee->id)) !== null) {
                    $inputs['statutory'] = $this->carriedStatutory($inputs, $sourceRow->inputs, $prior);
                }

                $run->rows()->create([
                    'payroll_employee_id' => $employee->id,
                    'beneficiary' => $employee->beneficiary,
                    'inputs' => $inputs,
                ]);
            }

            return $run;
        });
    }

    /** @param list<WorkTotal> $totals */
    public function saveWorkTotals(Team $team, int $runId, int $revision, array $totals): void
    {
        $this->locked($team, function (PayrollEmployer $employer) use ($runId, $revision, $totals): void {
            $run = $employer->runs()->with('rows')->findOrFail($runId);
            $this->checkRevision($run, $revision);
            if ($run->finalised_at !== null && count($totals) !== 1) {
                throw ValidationException::withMessages(['run' => 'Edit one employee’s worked totals at a time in finalised payroll.']);
            }
            $rows = $run->rows->keyBy('id');
            $prior = $run->finalised_at === null ? $this->previousFinalisedRun($run) : null;
            $priorRows = $prior?->rows->keyBy('payroll_employee_id');
            $periodEnd = Carbon::parse($run->period)->endOfMonth()->toDateString();
            $changed = false;

            foreach ($totals as $index => $total) {
                $row = $rows->get((int) $total['row_id']);
                abort_if($row === null, 404);

                $inputs = $this->editableInputs($run, $row);
                $previousUnits = $inputs['work_units'] ?? null;
                $workUnits = $this->workUnits($inputs, $total, $index, $run->period, $periodEnd);
                if ($workUnits === $previousUnits) {
                    continue;
                }

                $inputs['work_units'] = $workUnits;
                $inputs['statutory'] = array_map(fn (array $review): array => [...$review, 'stale' => true], $inputs['statutory']);
                if ($previousUnits === null && $workUnits !== null && $prior !== null && ($source = $priorRows?->get($row->payroll_employee_id)) !== null) {
                    $inputs['statutory'] += $this->carriedStatutory($inputs, $source->inputs, $prior);
                }

                $this->saveInputs($run, $row, $inputs);
                $changed = true;
            }

            if ($changed) {
                $run->increment('revision');
            }
        });
    }

    public function applyDirectoryPay(Team $team, int $runId, int $rowId, int $revision, PayBasis $basis, int $rate): void
    {
        $this->locked($team, function (PayrollEmployer $employer) use ($runId, $rowId, $revision, $basis, $rate): void {
            $run = $employer->runs()->findOrFail($runId);
            $row = $run->rows()->findOrFail($rowId);
            $this->checkRevision($run, $revision);
            $inputs = $this->editableInputs($run, $row);
            $employee = $employer->employees()->findOrFail($row->payroll_employee_id);

            if ($employee->pay_basis !== $basis || $employee->salary_sen !== $rate) {
                throw ValidationException::withMessages(['run' => 'The directory pay rate changed. Review the latest rate and try again.']);
            }

            $basisChanged = PayrollCalculator::payBasis($inputs) !== $basis;
            if (! $basisChanged && $inputs['salary_sen'] === $rate) {
                return;
            }

            $inputs['pay_basis'] = $basis->value;
            $inputs['salary_sen'] = $rate;
            $inputs['work_units'] = $basisChanged ? null : ($inputs['work_units'] ?? null);
            $inputs['proration'] = null;
            $inputs['statutory'] = array_map(fn (array $review): array => [...$review, 'stale' => true], $inputs['statutory']);

            $this->saveInputs($run, $row, $inputs);
            $run->increment('revision');
        });
    }

    public function fillMissingStatutory(Team $team, int $runId, int $revision, int $sourceId): int
    {
        return $this->locked($team, function (PayrollEmployer $employer) use ($runId, $revision, $sourceId): int {
            $run = $employer->runs()->with('rows')->findOrFail($runId);
            $this->checkRevision($run, $revision);
            if ($run->finalised_at !== null) {
                throw ValidationException::withMessages(['run' => 'Statutory carry-forward is only available for draft payroll.']);
            }
            $prior = $this->previousFinalisedRun($run);

            if ($prior === null || $prior->id !== $sourceId) {
                throw ValidationException::withMessages(['run' => 'The source payroll changed. Review the latest worksheet before filling amounts.']);
            }

            $priorRows = $prior->rows->keyBy('payroll_employee_id');
            $updated = 0;

            foreach ($run->rows as $row) {
                $sourceRow = $priorRows->get($row->payroll_employee_id);
                if ($sourceRow === null) {
                    continue;
                }

                $inputs = $row->inputs;
                $carried = $this->carriedStatutory($inputs, $sourceRow->inputs, $prior);
                if ($carried !== []) {
                    $row->update(['inputs' => [...$inputs, 'statutory' => $inputs['statutory'] + $carried]]);
                    $updated++;
                }
            }

            if ($updated > 0) {
                $run->increment('revision');
            }

            return $updated;
        });
    }

    public function canFillMissingStatutory(PayrollRun $run, PayrollRun $prior): bool
    {
        $priorRows = $prior->rows->keyBy('payroll_employee_id');

        return $run->rows->contains(function (PayrollRow $row) use ($priorRows): bool {
            $sourceRow = $priorRows->get($row->payroll_employee_id);

            return $sourceRow !== null && $this->missingStatutory($row->inputs, $sourceRow->inputs) !== [];
        });
    }

    /** @param Closure(PayInputs): PayInputs $change */
    public function revise(Team $team, int $runId, int $rowId, int $revision, Closure $change): void
    {
        $this->locked($team, function (PayrollEmployer $employer) use ($runId, $rowId, $revision, $change): void {
            $run = $employer->runs()->findOrFail($runId);
            $row = $run->rows()->findOrFail($rowId);
            $this->checkRevision($run, $revision);
            $inputs = $this->editableInputs($run, $row);
            $updated = $change($inputs);

            if ($updated !== $inputs) {
                $this->saveInputs($run, $row, $updated);
                $run->increment('revision');
            }
        });
    }

    /** @param 'start'|'apply'|'discard' $action */
    public function correctRow(Team $team, int $runId, int $rowId, int $revision, string $action): void
    {
        $this->locked($team, function (PayrollEmployer $employer) use ($runId, $rowId, $revision, $action): void {
            $run = $employer->runs()->whereNotNull('finalised_at')->findOrFail($runId);
            $row = $run->rows()->findOrFail($rowId);
            $this->checkRevision($run, $revision);

            if ($action === 'start') {
                if ($row->correction_inputs !== null) {
                    return;
                }

                $row->forceFill(['correction_inputs' => $row->inputs])->save();
            } else {
                $inputs = $this->editableInputs($run, $row);
                if ($action === 'apply' && $inputs !== $row->inputs) {
                    $result = $this->calculator->calculate($inputs);
                    if ($result['issues'] !== []) {
                        throw ValidationException::withMessages(['run' => implode('. ', $result['issues']).'.']);
                    }

                    $row->forceFill(['inputs' => $inputs, 'result' => $result]);
                }

                $row->forceFill(['correction_inputs' => null])->save();
            }

            $run->increment('revision');
        });
    }

    public function finalise(Team $team, int $runId, int $revision, int $actorId, ?int $comparisonId): PayrollRun
    {
        return $this->locked($team, function (PayrollEmployer $employer) use ($runId, $revision, $actorId, $comparisonId): PayrollRun {
            $run = $employer->runs()->with('rows')->findOrFail($runId);

            if ($run->finalised_at !== null) {
                return $run;
            }

            $this->checkRevision($run, $revision);
            $comparison = $this->comparison($run, $this->previousFinalisedRun($run));

            if (($comparison['id'] ?? null) !== $comparisonId) {
                throw ValidationException::withMessages(['run' => 'The comparison month changed. Review the updated worksheet before finalising.']);
            }

            if ($run->rows->isEmpty()) {
                throw ValidationException::withMessages(['run' => 'The worksheet has no employees.']);
            }

            foreach ($run->rows as $row) {
                $result = $this->calculator->calculate($row->inputs);

                if ($result['issues'] !== []) {
                    throw ValidationException::withMessages(['run' => $row->inputs['name'].' · '.implode('. ', $result['issues']).'.']);
                }

                $row->forceFill(['result' => $result])->save();
            }

            $run->forceFill([
                'finalised_at' => now(),
                'finalised_by' => $actorId,
                'employer_snapshot' => $employer->only(['name', 'work_location', 'jurisdiction']),
                'comparison_snapshot' => $comparison,
            ])->save();

            return $run;
        });
    }

    public function delete(Team $team, int $runId, int $revision, bool $finalised): string
    {
        return $this->locked($team, function (PayrollEmployer $employer) use ($runId, $revision, $finalised): string {
            $run = $employer->runs()->findOrFail($runId);

            if ($run->revision !== $revision || ($run->finalised_at !== null) !== $finalised) {
                throw ValidationException::withMessages(['run' => 'This payroll changed. Review it before deleting it.']);
            }

            $run->delete();

            return $run->period;
        });
    }

    public function previousFinalisedRun(PayrollRun $run): ?PayrollRun
    {
        return PayrollRun::query()->where('payroll_employer_id', $run->payroll_employer_id)
            ->where('period', '<', $run->period)->whereNotNull('finalised_at')
            ->latest('period')->with('rows')->first();
    }

    /** @return PayrollComparison|null */
    public function comparison(PayrollRun $run, ?PayrollRun $prior): ?array
    {
        if ($run->finalised_at !== null) {
            return $run->comparison_snapshot;
        }

        if ($prior === null) {
            return null;
        }

        $rows = [];

        foreach ($prior->rows as $row) {
            $rows[$row->payroll_employee_id] = ['name' => $row->inputs['name'], 'result' => $row->result];
        }

        return ['id' => $prior->id, 'period' => $prior->period, 'rows' => $rows];
    }

    /**
     * @param  PayInputs  $inputs
     * @param  PayInputs  $source
     * @return array<string, StatutoryReview>
     */
    private function missingStatutory(array $inputs, array $source): array
    {
        if (PayrollCalculator::needsWorkTotals($inputs)) {
            return [];
        }

        return array_diff_key(
            array_intersect_key($source['statutory'], PayrollCalculator::STATUTORY + PayrollCalculator::OPTIONAL_STATUTORY),
            $inputs['statutory'],
        );
    }

    /**
     * @param  PayInputs  $inputs
     * @param  PayInputs  $source
     * @return array<string, StatutoryReview>
     */
    private function carriedStatutory(array $inputs, array $source, PayrollRun $prior): array
    {
        $payBasis = PayrollCalculator::payBasis($inputs);
        $needsReview = $payBasis !== PayrollCalculator::payBasis($source)
            || $inputs['salary_sen'] !== $source['salary_sen']
            || $inputs['recurring'] !== $source['recurring']
            || ($inputs['work_units'] ?? null) !== ($source['work_units'] ?? null)
            || ($payBasis === PayBasis::Monthly && ($inputs['partial_month'] || $source['partial_month']))
            || $inputs['adjustments'] !== [] || $source['adjustments'] !== [];

        return array_map(fn (array $review): array => [
            ...$review,
            'stale' => $needsReview,
            'carried_from' => ['run_id' => $prior->id, 'month' => substr($prior->period, 0, 7)],
        ], $this->missingStatutory($inputs, $source));
    }

    /**
     * @param  PayInputs  $inputs
     * @param  WorkTotal  $total
     */
    private function workUnits(array $inputs, array $total, int $index, string $period, string $periodEnd): ?int
    {
        $basis = PayrollCalculator::payBasis($inputs);
        $days = $total['days'] ?? null;
        $hours = $total['hours'] ?? null;
        $minutes = $total['minutes'] ?? null;

        if ($basis === PayBasis::Monthly) {
            throw ValidationException::withMessages(["rows.$index.row_id" => 'Work totals are only available for daily and hourly employees.']);
        }

        if (($basis === PayBasis::Daily && ($hours !== null || $minutes !== null)) || ($basis === PayBasis::Hourly && $days !== null)) {
            throw ValidationException::withMessages(["rows.$index.row_id" => 'Enter a total that matches the employee’s pay basis.']);
        }

        if ($basis === PayBasis::Daily) {
            return $days === null ? null : PayrollCalculator::sen($days);
        }

        $start = Carbon::parse(max($period, $inputs['starts_on']), 'UTC');
        $end = Carbon::parse(min($periodEnd, $inputs['ends_on'] ?? $periodEnd), 'UTC');
        $activeDays = (int) $start->diffInDays($end) + 1;
        $units = $hours === null && $minutes === null ? null : (int) $hours * 60 + (int) $minutes;
        if ($units > $activeDays * 24 * 60) {
            throw ValidationException::withMessages(["rows.$index.hours" => 'Hours worked cannot exceed the employee’s active time this month.']);
        }

        return $units;
    }

    private function checkRevision(PayrollRun $run, int $revision): void
    {
        if ($run->revision !== $revision) {
            throw ValidationException::withMessages(['run' => 'The worksheet changed. Review the latest values and try again.']);
        }
    }

    /** @return PayInputs */
    private function editableInputs(PayrollRun $run, PayrollRow $row): array
    {
        if ($run->finalised_at === null) {
            return $row->inputs;
        }

        return $row->correction_inputs
            ?? throw ValidationException::withMessages(['run' => 'Open a correction to edit this finalised record.']);
    }

    /** @param PayInputs $inputs */
    private function saveInputs(PayrollRun $run, PayrollRow $row, array $inputs): void
    {
        $column = $run->finalised_at === null ? 'inputs' : 'correction_inputs';
        $row->forceFill([$column => $inputs])->save();
    }
}
