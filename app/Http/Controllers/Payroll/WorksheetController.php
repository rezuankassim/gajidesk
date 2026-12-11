<?php

namespace App\Http\Controllers\Payroll;

use App\Actions\Payroll\ManagePayroll;
use App\Actions\Payroll\PayrollCalculator;
use App\Enums\PayBasis;
use App\Http\Controllers\Controller;
use App\Models\PayrollRow;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WorksheetController extends Controller
{
    public function index(Request $request, Team $payrollTeam, ManagePayroll $payroll, PayrollCalculator $calculator): Response
    {
        $request->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $month = $request->query('month', Date::now('Asia/Kuching')->format('Y-m'));
        $employer = $payrollTeam->payrollEmployer()->first();
        $run = $employer?->runs()->where('period', $month.'-01')->with('rows')->first();
        $prior = $run && $run->finalised_at === null ? $payroll->previousFinalisedRun($run) : null;
        $comparison = $run ? $payroll->comparison($run, $prior) : null;
        $previousRows = $comparison['rows'] ?? [];
        $editableEmployeeIds = $run?->rows
            ->filter(fn (PayrollRow $row): bool => $run->finalised_at === null || $row->correction_inputs !== null)
            ->pluck('payroll_employee_id')->all() ?? [];
        $directoryEmployees = $employer && $editableEmployeeIds !== []
            ? $employer->employees()->whereKey($editableEmployeeIds)->get(['id', 'pay_basis', 'salary_sen'])->keyBy('id')
            : collect();
        $rows = $run?->rows->map(function (PayrollRow $row) use ($calculator, $previousRows, $comparison, $directoryEmployees): array {
            $result = $row->result ?? $calculator->calculate($row->inputs);
            $previous = $previousRows[$row->payroll_employee_id]['result'] ?? null;
            $canCompare = $result['net'] !== null && ($previous['net'] ?? null) !== null;
            $changes = $canCompare ? $calculator->changes($result, $previous) : [];
            $employee = $directoryEmployees->get($row->payroll_employee_id);
            $editableInputs = $row->correction_inputs ?? $row->inputs;
            $directoryPayChanged = $employee !== null && (
                $employee->pay_basis !== PayrollCalculator::payBasis($editableInputs) || $employee->salary_sen !== $editableInputs['salary_sen']
            );
            $directoryPay = $directoryPayChanged ? ['pay_basis' => $employee->pay_basis->value, 'salary_sen' => $employee->salary_sen] : null;

            return [
                'id' => $row->id,
                'inputs' => $row->inputs,
                'directory_pay' => $row->correction_inputs === null ? $directoryPay : null,
                'correction' => $row->correction_inputs === null ? null : [
                    'inputs' => $row->correction_inputs,
                    'result' => $calculator->calculate($row->correction_inputs),
                    'directory_pay' => $directoryPay,
                ],
                'result' => $result,
                'delta' => $canCompare ? $result['net'] - $previous['net'] : null,
                'new_employee' => $comparison !== null && $previous === null,
                'changes' => $changes,
            ];
        })->sortBy(
            fn (array $row) => preg_replace('/(?<![0-9])0+(?=[0-9])/', '', $row['inputs']['code']),
            SORT_NATURAL | SORT_FLAG_CASE,
        )->values() ?? collect();

        $resolved = $rows->filter(fn (array $row): bool => $row['result']['net'] !== null);
        $departures = array_diff_key($previousRows, array_fill_keys($run?->rows->pluck('payroll_employee_id')->all() ?? [], true));

        return Inertia::render('payroll/worksheet', [
            'employer' => $run->employer_snapshot ?? $employer?->only(['name', 'work_location', 'jurisdiction']),
            'month' => $month,
            'months' => $employer?->runs()->latest('period')->get(['period', 'finalised_at'])
                ->map(fn ($run) => ['month' => substr($run->period, 0, 7), 'finalised' => $run->finalised_at !== null]),
            'run' => $run?->only(['id', 'revision', 'finalised_at']),
            'rows' => $rows,
            'previous' => $comparison === null ? null : ['id' => $comparison['id'], 'month' => substr($comparison['period'], 0, 7)],
            'canFillMissingStatutory' => $run !== null && $prior !== null && $payroll->canFillMissingStatutory($run, $prior),
            'departures' => array_column($departures, 'name'),
            'totals' => [
                'headcount' => $rows->count(),
                'issues' => $rows->filter(fn (array $row): bool => $row['result']['issues'] !== [])->count(),
                'unresolved' => $rows->count() - $resolved->count(),
                'estimated' => $resolved->filter(fn (array $row): bool => $row['result']['estimated'])->count(),
                'earnings' => $resolved->sum('result.earnings'),
                'reimbursements' => $resolved->sum('result.reimbursements'),
                'deductions' => $resolved->sum('result.deductions'),
                'contributions' => $resolved->sum('result.contributions'),
                'net' => $resolved->sum('result.net'),
            ],
            'statutoryLabels' => PayrollCalculator::STATUTORY,
            'optionalStatutoryLabels' => PayrollCalculator::OPTIONAL_STATUTORY,
            'adjustmentLabels' => PayrollCalculator::ADJUSTMENTS,
        ]);
    }

    public function store(Request $request, Team $payrollTeam, ManagePayroll $payroll): RedirectResponse
    {
        $validated = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $run = $payroll->create($payrollTeam, $validated['month'].'-01');

        return $this->worksheet($payrollTeam, $run->period);
    }

    public function carryForward(Request $request, Team $payrollTeam, int $run, ManagePayroll $payroll): RedirectResponse
    {
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'source_id' => ['required', 'integer', 'min:1'],
        ]);

        $updated = $payroll->fillMissingStatutory($payrollTeam, $run, (int) $validated['revision'], (int) $validated['source_id']);
        $message = $updated > 0
            ? 'Filled missing statutory amounts for '.$updated.' '.Str::plural('employee', $updated).'.'
            : 'There are no missing statutory amounts to fill from that month.';
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }

    public function workTotals(Request $request, Team $payrollTeam, int $run, ManagePayroll $payroll): RedirectResponse
    {
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'rows' => ['required', 'array', 'list'],
            'rows.*' => ['required', 'array:row_id,days,hours,minutes'],
            'rows.*.row_id' => ['required', 'integer', 'min:1', 'distinct'],
            'rows.*.days' => ['nullable', 'string', PayrollCalculator::MONEY],
            'rows.*.hours' => ['nullable', 'regex:/\A[0-9]{1,3}\z/'],
            'rows.*.minutes' => ['nullable', 'regex:/\A[0-5]?[0-9]\z/'],
        ], [
            'rows.*.days.regex' => 'Enter days with up to two decimal places.',
            'rows.*.hours.regex' => 'Enter a whole number of hours.',
            'rows.*.minutes.regex' => 'Enter minutes from 0 to 59.',
        ]);

        $payroll->saveWorkTotals($payrollTeam, $run, (int) $validated['revision'], $validated['rows']);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Days and hours saved.']);

        return back();
    }

    public function applyDirectoryPay(Request $request, Team $payrollTeam, int $run, int $row, ManagePayroll $payroll): RedirectResponse
    {
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'pay_basis' => ['required', Rule::enum(PayBasis::class)],
            'salary_sen' => ['required', 'integer', 'min:0'],
        ]);

        $payroll->applyDirectoryPay($payrollTeam, $run, $row, (int) $validated['revision'], PayBasis::from($validated['pay_basis']), (int) $validated['salary_sen']);
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Directory pay applied to this worksheet.']);

        return back();
    }

    public function adjustments(Request $request, Team $payrollTeam, int $run, int $row, ManagePayroll $payroll): RedirectResponse
    {
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'adjustments' => ['present', 'array', 'list', 'max:30'],
            'adjustments.*' => ['array:type,label,amount,reason'],
            'adjustments.*.type' => ['required', Rule::in(array_keys(PayrollCalculator::ADJUSTMENTS))],
            'adjustments.*.label' => ['nullable', 'string', 'max:100'],
            'adjustments.*.amount' => ['required', 'string', PayrollCalculator::MONEY],
            'adjustments.*.reason' => ['nullable', 'string', 'max:500'],
            'proration_amount' => ['nullable', 'required_with:proration_reason', 'string', PayrollCalculator::MONEY],
            'proration_reason' => ['nullable', 'required_with:proration_amount', 'string', 'max:500'],
        ]);

        $payroll->revise($payrollTeam, $run, $row, (int) $validated['revision'], function (array $inputs) use ($validated): array {
            $adjustments = [];
            foreach ($validated['adjustments'] as $index => $item) {
                if (in_array($item['type'], ['addition', 'deduction'], true) && blank($item['label'] ?? null)) {
                    throw ValidationException::withMessages(["adjustments.$index.label" => 'Enter a name for this adjustment.']);
                }
                if (in_array($item['type'], ['overtime', 'unpaid_leave'], true) && blank($item['reason'] ?? null)) {
                    throw ValidationException::withMessages(["adjustments.$index.reason" => 'Enter how you verified the amount.']);
                }
                $adjustments[] = [
                    'type' => $item['type'],
                    'label' => $item['label'] ?? '',
                    'sen' => PayrollCalculator::sen($item['amount']),
                    'reason' => $item['reason'] ?? null,
                ];
            }

            $monthly = PayrollCalculator::payBasis($inputs) === PayBasis::Monthly;
            if (! $monthly && isset($validated['proration_amount'])) {
                throw ValidationException::withMessages(['proration_amount' => 'Enter worked totals for this employee instead.']);
            }

            $proration = $monthly && $inputs['partial_month'] && isset($validated['proration_amount'])
                ? ['sen' => PayrollCalculator::sen($validated['proration_amount']), 'reason' => $validated['proration_reason']]
                : null;

            if ($inputs['proration'] !== $proration || $inputs['adjustments'] !== $adjustments) {
                $inputs['statutory'] = array_map(fn (array $review): array => [...$review, 'stale' => true], $inputs['statutory']);
            }

            return [...$inputs, 'proration' => $proration, 'adjustments' => $adjustments];
        });

        return back();
    }

    public function statutory(Request $request, Team $payrollTeam, int $run, int $row, ManagePayroll $payroll): RedirectResponse
    {
        $components = PayrollCalculator::STATUTORY + PayrollCalculator::OPTIONAL_STATUTORY;
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'statutory' => ['required', 'array:'.implode(',', array_keys($components))],
            'statutory.*' => ['array:basis,amount,reason'],
            'statutory.*.basis' => ['required', Rule::in(['verified', 'not_applicable'])],
            'statutory.*.amount' => ['required_if:statutory.*.basis,verified', 'nullable', 'string', PayrollCalculator::MONEY],
            'statutory.*.reason' => ['nullable', 'string', 'max:500'],
        ], [
            'statutory.*.basis.required' => 'Select a basis.',
            'statutory.*.amount.required_if' => 'Enter the verified amount, including 0.00 if applicable.',
            'statutory.*.amount.regex' => 'Enter an amount in RM with up to two decimal places.',
        ]);

        $payroll->revise($payrollTeam, $run, $row, (int) $validated['revision'], function (array $inputs) use ($request, $validated): array {
            if (PayrollCalculator::needsWorkTotals($inputs)) {
                throw ValidationException::withMessages(['run' => 'Save the worked total before verifying statutory amounts.']);
            }

            $reviews = $inputs['statutory'];
            foreach ($validated['statutory'] as $key => $entry) {
                $amount = Arr::get($entry, 'amount');
                if ($entry['basis'] === 'not_applicable' && $amount !== null) {
                    throw ValidationException::withMessages(["statutory.$key.amount" => 'Clear the amount when confirming this is inapplicable.']);
                }
                $review = [
                    'basis' => $entry['basis'],
                    'sen' => $amount === null ? 0 : PayrollCalculator::sen($amount),
                    'reason' => $entry['reason'] ?? null,
                ];
                if (empty($reviews[$key]['stale']) && $review === Arr::only($reviews[$key] ?? [], ['basis', 'sen', 'reason'])) {
                    continue;
                }
                $reviews[$key] = $review + ['actor_id' => $request->user()->id, 'reviewed_at' => now()->toISOString()];
            }

            return [...$inputs, 'statutory' => $reviews];
        });

        return back();
    }

    public function finalise(Request $request, Team $payrollTeam, int $run, ManagePayroll $payroll): RedirectResponse
    {
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'comparison_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $finalised = $payroll->finalise($payrollTeam, $run, (int) $validated['revision'], $request->user()->id, isset($validated['comparison_id']) ? (int) $validated['comparison_id'] : null);

        return $this->worksheet($payrollTeam, $finalised->period);
    }

    public function correctRow(Request $request, Team $payrollTeam, int $run, int $row, ManagePayroll $payroll): RedirectResponse
    {
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'action' => ['required', Rule::in(['start', 'apply', 'discard'])],
        ]);

        $payroll->correctRow($payrollTeam, $run, $row, (int) $validated['revision'], $validated['action']);

        if ($validated['action'] === 'apply') {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Payroll record updated.']);
        }

        return back();
    }

    public function destroy(Request $request, Team $payrollTeam, int $run, ManagePayroll $payroll): RedirectResponse
    {
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'finalised' => ['required', 'boolean'],
        ]);
        $period = $payroll->delete($payrollTeam, $run, (int) $validated['revision'], $request->boolean('finalised'));

        Inertia::clearHistory();
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Payroll deleted.']);

        return $this->worksheet($payrollTeam, $period);
    }

    public function payslip(Team $payrollTeam, int $run, int $row): Response
    {
        $run = $payrollTeam->payrollEmployer()->firstOrFail()->runs()->whereNotNull('finalised_at')->findOrFail($run);
        $row = $run->rows()->findOrFail($row);
        $result = $row->result;
        $result['items'] = array_map(function (array $item): array {
            if (blank($item['detail'] ?? null) && Str::startsWith($item['key'], ['adjustments:', 'recurring:'])) {
                $note = trim($item['reason'] ?? '');

                if ($note !== '') {
                    $item['detail'] = $note;
                }
            }

            return $item;
        }, $result['items']);

        return Inertia::render('payroll/payslip', [
            'employer' => $run->employer_snapshot,
            'month' => substr($run->period, 0, 7),
            'employee' => Arr::only($row->inputs, ['name', 'code']),
            'result' => $result,
        ]);
    }

    private function worksheet(Team $payrollTeam, string $period): RedirectResponse
    {
        return to_route('payroll.index', ['payroll_team' => $payrollTeam, 'month' => substr($period, 0, 7)]);
    }
}
