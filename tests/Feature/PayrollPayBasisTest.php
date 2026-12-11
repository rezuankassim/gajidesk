<?php

use App\Actions\Payroll\PayrollCalculator;
use App\Enums\PayBasis;
use App\Enums\TeamRole;
use App\Models\PayrollEmployee;
use App\Models\PayrollEmployer;
use App\Models\PayrollRun;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Arr;

function createWorkWorksheet(PayrollEmployer $employer, string $month): PayrollRun
{
    test()->post(route('payroll.store', ['payroll_team' => $employer->team_id]), ['month' => $month])
        ->assertSessionHasNoErrors();

    return $employer->runs()->where('period', $month.'-01')->sole();
}

function reviewWorkWorksheet(PayrollEmployer $employer, PayrollRun $run): void
{
    foreach ($run->rows as $row) {
        test()->patch(route('payroll.statutory', [$employer->team_id, $run, $row]), [
            'revision' => $run->refresh()->revision,
            'statutory' => array_fill_keys(array_keys(PayrollCalculator::STATUTORY), ['basis' => 'not_applicable']),
        ])->assertSessionHasNoErrors();
    }
}

it('saves the selected pay basis and defaults existing directory requests to monthly', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $employer = PayrollEmployer::factory()->for($admin->currentTeam)->create();
    $endpoint = route('payroll.employees.store', ['payroll_team' => $employer->team_id]);
    $employee = ['name' => 'Rate example', 'code' => 'EMP-01', 'starts_on' => '2026-01-01', 'salary' => '128.25', 'recurring' => []];

    $this->actingAs($admin)->post($endpoint, [...$employee, 'pay_basis' => 'weekly'])->assertSessionHasErrors('pay_basis');
    $this->post($endpoint, $employee)->assertSessionHasNoErrors();
    $record = $employer->employees()->sole();
    expect($record->pay_basis)->toBe(PayBasis::Monthly);
    $this->put(route('payroll.employees.update', [$employer->team_id, $record]), [...$employee, 'pay_basis' => 'daily'])
        ->assertSessionHasNoErrors();

    $this->get(route('payroll.directory', ['payroll_team' => $employer->team_id]))->assertInertia(fn ($page) => $page
        ->where('employees.0.pay_basis', 'daily')
        ->where('employees.0.salary_sen', 12_825));
});

it('applies updated directory pay to a draft and calculates basic pay from that month’s work', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $employer = PayrollEmployer::factory()->for($admin->currentTeam)->create();
    $employee = PayrollEmployee::factory()->recycle($employer)->create();
    $this->actingAs($admin);
    $run = createWorkWorksheet($employer, '2026-12');
    $row = $run->rows()->sole();
    $row->update(['inputs' => Arr::except($row->inputs, ['pay_basis', 'work_units'])]);
    reviewWorkWorksheet($employer, $run);

    $this->put(route('payroll.employees.update', [$employer->team_id, $employee]), [
        ...$employee->only(['name', 'code', 'starts_on']),
        'salary' => '20.00',
        'pay_basis' => 'hourly',
        'recurring' => [],
    ])->assertSessionHasNoErrors();

    $worksheet = route('payroll.index', ['payroll_team' => $employer->team_id, 'month' => '2026-12']);
    $this->get($worksheet)->assertInertia(fn ($page) => $page
        ->where('rows.0.result.basic', 320_000)
        ->where('rows.0.directory_pay', ['pay_basis' => 'hourly', 'salary_sen' => 2_000]));

    $apply = route('payroll.apply-directory-pay', [$employer->team_id, $run, $row]);
    $hours = ['pay_basis' => 'hourly', 'salary_sen' => 2_000];
    $revision = $run->refresh()->revision;
    $this->patch($apply, ['revision' => $revision, ...$hours, 'salary_sen' => 1_900])->assertSessionHasErrors('run');
    $this->patch($apply, ['revision' => $revision - 1, ...$hours])->assertSessionHasErrors('run');
    $this->patch($apply, ['revision' => $revision, ...$hours])->assertSessionHasNoErrors();
    expect($row->refresh()->inputs['statutory']['epf_employee']['stale'])->toBeTrue();
    $this->get($worksheet)->assertInertia(fn ($page) => $page
        ->where('rows.0.directory_pay', null)
        ->where('rows.0.inputs.pay_basis', 'hourly')
        ->where('rows.0.inputs.work_units', null)
        ->where('rows.0.result.basic', null));

    $work = route('payroll.work-totals', [$employer->team_id, $run]);
    $this->patch($work, [
        'revision' => $run->refresh()->revision,
        'rows' => [['row_id' => $row->id, 'hours' => '8', 'minutes' => '30']],
    ])->assertSessionHasNoErrors();
    $this->get($worksheet)->assertInertia(fn ($page) => $page->where('rows.0.result.basic', 17_000));

    $employee->update(['salary_sen' => 2_400]);
    $this->patch($apply, ['revision' => $run->refresh()->revision, ...$hours, 'salary_sen' => 2_400])->assertSessionHasNoErrors();
    $this->get($worksheet)->assertInertia(fn ($page) => $page
        ->where('rows.0.inputs.work_units', 510)
        ->where('rows.0.result.basic', 20_400));

    $employee->update(['pay_basis' => PayBasis::Daily, 'salary_sen' => 10_000]);
    $this->patch($apply, ['revision' => $run->refresh()->revision, 'pay_basis' => 'daily', 'salary_sen' => 10_000])
        ->assertSessionHasNoErrors();
    expect($row->refresh()->inputs['work_units'])->toBeNull();
    $this->patch($work, [
        'revision' => $run->refresh()->revision,
        'rows' => [['row_id' => $row->id, 'days' => '2.5']],
    ])->assertSessionHasNoErrors();
    $this->get($worksheet)->assertInertia(fn ($page) => $page->where('rows.0.result.basic', 25_000));

    reviewWorkWorksheet($employer, $run->refresh());
    $this->post(route('payroll.finalise', [$employer->team_id, $run]), ['revision' => $run->refresh()->revision])->assertSessionHasNoErrors();
    $employee->update(['salary_sen' => 12_000]);
    $this->patch($apply, ['revision' => $run->refresh()->revision, 'pay_basis' => 'daily', 'salary_sen' => 12_000])
        ->assertSessionHasErrors('run');
    $this->get(route('payroll.payslip', [$employer->team_id, $run, $row]))->assertInertia(fn ($page) => $page
        ->component('payroll/payslip')
        ->where('result.items.0.label', 'Basic pay')
        ->where('result.items.0.detail', '2.5 days × RM100.00/day')
        ->where('result.items.0.sen', 25_000)
        ->where('result.net', 25_000));
});

it('calculates and finalises mixed pay using the saved rate and worked units', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $employer = PayrollEmployer::factory()->for($admin->currentTeam)->create();
    $factory = PayrollEmployee::factory()->recycle($employer);
    $factory->create(['code' => 'EMP-01']);
    $factory->create(['code' => 'EMP-02', 'pay_basis' => PayBasis::Daily, 'salary_sen' => 10_101, 'starts_on' => '2026-12-30']);
    $hourly = $factory->create(['code' => 'EMP-03', 'pay_basis' => PayBasis::Hourly, 'salary_sen' => 1_001]);
    $this->actingAs($admin);

    $run = createWorkWorksheet($employer, '2026-12');
    [$monthlyRow, $dailyRow, $hourlyRow] = $run->rows;
    $monthlyRow->update(['inputs' => Arr::except($monthlyRow->inputs, ['pay_basis', 'work_units'])]);
    $endpoint = route('payroll.work-totals', [$employer->team_id, $run]);
    $finalise = route('payroll.finalise', [$employer->team_id, $run]);
    $this->post($finalise, ['revision' => $run->revision])->assertSessionHasErrors('run');
    $this->patch(route('payroll.statutory', [$employer->team_id, $run, $dailyRow]), [
        'revision' => $run->revision, 'statutory' => ['epf_employee' => ['basis' => 'not_applicable']],
    ])->assertSessionHasErrors('run');

    $hourly->update(['salary_sen' => 2_000, 'pay_basis' => PayBasis::Monthly]);
    $this->patch($endpoint, [
        'revision' => $run->revision,
        'rows' => [
            ['row_id' => $dailyRow->id, 'days' => '32.50'],
            ['row_id' => $hourlyRow->id, 'hours' => 1, 'minutes' => '30'],
        ],
    ])->assertSessionHasNoErrors();
    expect($run->refresh()->revision)->toBe(1);

    $this->get(route('payroll.index', ['payroll_team' => $employer->team_id, 'month' => '2026-12']))->assertInertia(fn ($page) => $page
        ->where('rows.0.result.basic', 320_000)
        ->where('rows.1.inputs.partial_month', true)
        ->where('rows.1.inputs.work_units', 3_250)
        ->where('rows.1.result.basic', 328_283)
        ->where('rows.2.inputs.pay_basis', 'hourly')
        ->where('rows.2.inputs.work_units', 90)
        ->where('rows.2.result.basic', 1_502));
    reviewWorkWorksheet($employer, $run);
    $this->post($finalise, ['revision' => $run->refresh()->revision])->assertSessionHasNoErrors();
    $this->get(route('payroll.payslip', [$employer->team_id, $run, $hourlyRow]))->assertInertia(fn ($page) => $page
        ->where('result.net', 1_502)
        ->where('result.items.0.detail', '1h 30m × RM10.01/hour'));
    $this->get(route('payroll.payment', [$employer->team_id, $run]))->assertInertia(fn ($page) => $page
        ->where('batch.total', 649_785));
});

it('corrects worked totals for one employee in a finalised payroll', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $employer = PayrollEmployer::factory()->for($admin->currentTeam)->create();
    $factory = PayrollEmployee::factory()->recycle($employer);
    $factory->create(['code' => 'EMP-01', 'pay_basis' => PayBasis::Daily, 'salary_sen' => 10_000]);
    $factory->create(['code' => 'EMP-02', 'pay_basis' => PayBasis::Daily, 'salary_sen' => 10_000]);
    $this->actingAs($admin);
    $run = createWorkWorksheet($employer, '2026-12');
    [$row, $other] = $run->rows;
    $work = route('payroll.work-totals', [$employer->team_id, $run]);
    $entries = [['row_id' => $row->id, 'days' => '10'], ['row_id' => $other->id, 'days' => '10']];
    $this->patch($work, ['revision' => $run->revision, 'rows' => $entries])->assertSessionHasNoErrors();
    reviewWorkWorksheet($employer, $run);
    $this->post(route('payroll.finalise', [$employer->team_id, $run]), [
        'revision' => $run->refresh()->revision,
    ])->assertSessionHasNoErrors();

    $correction = route('payroll.correct-row', [$employer->team_id, $run, $row]);
    $this->patch($correction, ['action' => 'start', 'revision' => $run->revision])->assertSessionHasNoErrors();
    $entries[0]['days'] = '11.5';
    $this->patch($work, ['revision' => $run->refresh()->revision, 'rows' => $entries])->assertSessionHasErrors('run');
    $this->patch($work, ['revision' => $run->revision, 'rows' => [$entries[0]]])->assertSessionHasNoErrors();
    $this->patch(route('payroll.statutory', [$employer->team_id, $run, $row]), [
        'revision' => $run->refresh()->revision,
        'statutory' => array_fill_keys(array_keys(PayrollCalculator::STATUTORY), ['basis' => 'not_applicable']),
    ])->assertSessionHasNoErrors();
    $this->patch($correction, ['action' => 'apply', 'revision' => $run->refresh()->revision])->assertSessionHasNoErrors();

    expect($row->refresh()->result['net'])->toBe(115_000);
    expect($other->refresh()->result['net'])->toBe(100_000);
});

it('rolls back invalid batches and distinguishes cleared and zero worked totals', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $employer = PayrollEmployer::factory()->for($admin->currentTeam)->create();
    $factory = PayrollEmployee::factory()->recycle($employer);
    $factory->create(['code' => 'EMP-01', 'pay_basis' => PayBasis::Hourly, 'recurring' => [['type' => 'addition', 'label' => 'Allowance', 'sen' => 2_000]]]);
    $factory->create(['code' => 'EMP-02', 'pay_basis' => PayBasis::Daily, 'starts_on' => '2026-12-31']);
    $factory->create(['code' => 'EMP-03']);
    $this->actingAs($admin);
    $run = createWorkWorksheet($employer, '2026-12');
    [$hourly, $daily, $monthly] = $run->rows;
    $endpoint = route('payroll.work-totals', [$employer->team_id, $run]);
    $hourlyZero = ['row_id' => $hourly->id, 'minutes' => '00'];

    $this->patch($endpoint, ['revision' => 0, 'rows' => [$hourlyZero, ['row_id' => $daily->id, 'hours' => '1']]])
        ->assertSessionHasErrors('rows.1.row_id');
    expect($hourly->refresh()->inputs['work_units'])->toBeNull();
    expect($run->refresh()->revision)->toBe(0);
    $this->patch($endpoint, ['revision' => 0, 'rows' => [['row_id' => $hourly->id, 'minutes' => '60']]])
        ->assertSessionHasErrors('rows.0.minutes');
    $this->patch($endpoint, ['revision' => 0, 'rows' => [$hourlyZero, $hourlyZero]])
        ->assertSessionHasErrors('rows.1.row_id');
    $this->patch($endpoint, ['revision' => 0, 'rows' => [['row_id' => $monthly->id, 'days' => '1']]])
        ->assertSessionHasErrors('rows.0.row_id');

    $this->patch($endpoint, ['revision' => 0, 'rows' => [$hourlyZero, ['row_id' => $daily->id, 'days' => '0']]])
        ->assertSessionHasNoErrors();
    $this->patch($endpoint, ['revision' => 0, 'rows' => [$hourlyZero]])->assertSessionHasErrors('run');
    $this->patch($endpoint, ['revision' => 1, 'rows' => [$hourlyZero]])->assertSessionHasNoErrors();
    expect($run->refresh()->revision)->toBe(1);
    $worksheet = route('payroll.index', ['payroll_team' => $employer->team_id, 'month' => '2026-12']);
    $this->get($worksheet)->assertInertia(fn ($page) => $page
        ->where('rows.0.inputs.work_units', 0)
        ->where('rows.0.result.basic', 0)
        ->where('rows.0.result.earnings', 2_000));

    $this->patch($endpoint, ['revision' => 1, 'rows' => [['row_id' => $daily->id, 'days' => null]]])->assertSessionHasNoErrors();
    expect($daily->refresh()->inputs['work_units'])->toBeNull();
    $this->patch($endpoint, ['revision' => 2, 'rows' => [['row_id' => $daily->id, 'days' => '0']]])->assertSessionHasNoErrors();
    reviewWorkWorksheet($employer, $run);
    $this->post(route('payroll.finalise', [$employer->team_id, $run]), ['revision' => $run->refresh()->revision])->assertSessionHasNoErrors();
    $this->get(route('payroll.payment', [$employer->team_id, $run]))->assertInertia(fn ($page) => $page
        ->where('batch.excluded.0', $daily->inputs['name'])
        ->where('batch.total', 322_000));
    $this->patch($endpoint, ['revision' => $run->revision, 'rows' => [$hourlyZero]])->assertSessionHasErrors('run');
});

it('carries statutory amounts once work is saved and requires review after worked totals change', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $employer = PayrollEmployer::factory()->for($admin->currentTeam)->create();
    PayrollEmployee::factory()->recycle($employer)->create(['pay_basis' => PayBasis::Daily, 'salary_sen' => 12_000]);
    $this->actingAs($admin);
    $source = createWorkWorksheet($employer, '2026-10');
    $this->patch(route('payroll.work-totals', [$employer->team_id, $source]), [
        'revision' => 0, 'rows' => [['row_id' => $source->rows()->sole()->id, 'days' => '10']],
    ])->assertSessionHasNoErrors();
    reviewWorkWorksheet($employer, $source);
    $this->post(route('payroll.finalise', [$employer->team_id, $source]), ['revision' => $source->refresh()->revision])->assertSessionHasNoErrors();

    $matching = createWorkWorksheet($employer, '2026-11');
    $different = createWorkWorksheet($employer, '2026-12');
    $matchingRow = $matching->rows()->sole();
    $differentRow = $different->rows()->sole();
    expect($matchingRow->inputs['statutory'])->toBe([]);
    $this->patch(route('payroll.work-totals', [$employer->team_id, $different]), [
        'revision' => 0, 'rows' => [['row_id' => $differentRow->id, 'days' => '9']],
    ])->assertSessionHasNoErrors();
    expect($differentRow->refresh()->inputs['statutory']['epf_employee']['stale'])->toBeTrue();

    $endpoint = route('payroll.work-totals', [$employer->team_id, $matching]);
    $this->patch($endpoint, ['revision' => 0, 'rows' => [['row_id' => $matchingRow->id, 'days' => '10.00']]])->assertSessionHasNoErrors();
    expect($matchingRow->refresh()->inputs['statutory']['epf_employee'])->toMatchArray([
        'stale' => false, 'carried_from' => ['run_id' => $source->id, 'month' => '2026-10'],
    ]);
    $this->patch($endpoint, ['revision' => 1, 'rows' => [['row_id' => $matchingRow->id, 'days' => '11']]])->assertSessionHasNoErrors();
    expect($matchingRow->refresh()->inputs['statutory']['epf_employee']['stale'])->toBeTrue();
    $this->post(route('payroll.finalise', [$employer->team_id, $matching]), [
        'revision' => $matching->refresh()->revision, 'comparison_id' => $source->id,
    ])->assertSessionHasErrors('run');
});

it('rejects foreign runs and foreign rows without saving any worked totals', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $employer = PayrollEmployer::factory()->for($admin->currentTeam)->create();
    $otherTeam = Team::factory()->create();
    $otherTeam->members()->attach($admin, ['role' => TeamRole::Owner]);
    $other = PayrollEmployer::factory()->for($otherTeam)->create();
    PayrollEmployee::factory()->recycle($employer)->create(['pay_basis' => PayBasis::Daily]);
    PayrollEmployee::factory()->recycle($other)->create(['pay_basis' => PayBasis::Daily]);
    $this->actingAs($admin);
    $run = createWorkWorksheet($employer, '2026-12');
    $foreign = createWorkWorksheet($other, '2026-12');
    $localRow = $run->rows()->sole();
    $foreignRow = $foreign->rows()->sole();
    $totals = [['row_id' => $localRow->id, 'days' => '10'], ['row_id' => $foreignRow->id, 'days' => '10']];

    $this->patch(route('payroll.work-totals', [$employer->team_id, $run]), ['revision' => 0, 'rows' => $totals])->assertNotFound();
    $this->patch(route('payroll.work-totals', [$employer->team_id, $foreign]), ['revision' => 0, 'rows' => $totals])->assertNotFound();
    expect($localRow->refresh()->inputs['work_units'])->toBeNull();
    expect($foreignRow->refresh()->inputs['work_units'])->toBeNull();
});
