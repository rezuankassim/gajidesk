<?php

use App\Actions\Payroll\PayrollCalculator;
use App\Enums\TeamRole;
use App\Models\PayrollEmployee;
use App\Models\PayrollEmployer;
use App\Models\PayrollRun;
use App\Models\Team;
use App\Models\User;
use Database\Seeders\PayrollDemoSeeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

function seedPayroll(): array
{
    test()->travelTo(now('Asia/Kuching')->setDate(2026, 11, 22)->setTime(10, 0));
    test()->seed(PayrollDemoSeeder::class);
    $admin = User::query()->where('email', PayrollDemoSeeder::EMAIL)->firstOrFail();
    $prior = PayrollRun::query()->where('period', '2026-10-01')->firstOrFail();
    $draft = PayrollRun::query()->where('period', '2026-11-01')->firstOrFail();

    return [$admin, $prior, $draft];
}

function statutoryInput(string $reason = 'Verified against fictional payroll records.'): array
{
    $amounts = ['350.00', '410.00', '15.75', '55.15', '6.30', '6.30', '0.00'];

    return array_combine([...array_keys(PayrollCalculator::STATUTORY), 'pcb_employee'], array_map(fn (string $amount): array => [
        'basis' => 'verified', 'amount' => $amount, 'reason' => $reason,
    ], $amounts));
}

function resolvePayrollJoiner(Team $team, PayrollRun $run): void
{
    $row = $run->rows()->reorder('id', 'desc')->firstOrFail();
    test()->patch(route('payroll.adjustments', [$team->id, $run->id, $row->id]), [
        'revision' => $run->refresh()->revision,
        'adjustments' => [],
        'proration_amount' => '1800.00',
        'proration_reason' => 'Reviewed Sarawak demo proration.',
    ])->assertSessionHasNoErrors();
    test()->patch(route('payroll.statutory', [$team->id, $run->id, $row->id]), [
        'revision' => $run->refresh()->revision,
        'statutory' => statutoryInput(),
    ])->assertSessionHasNoErrors();
}

function payrollCsvRows(string $csv): array
{
    $stream = fopen('php://memory', 'w+');
    fwrite($stream, $csv);
    rewind($stream);
    fgetcsv($stream, escape: '');
    $rows = [];

    while (($row = fgetcsv($stream, escape: '')) !== false) {
        $rows[$row[2]] = $row;
    }

    fclose($stream);

    return $rows;
}

it('opens the worksheet for the verified payroll administrator and protects every payroll surface', function () {
    [$admin, $prior] = seedPayroll();
    $team = $admin->currentTeam;
    $row = $prior->rows()->firstOrFail();

    $this->get(route('payroll.index', ['payroll_team' => $team]))->assertRedirect(route('login'));
    $fillEndpoint = route('payroll.carry-forward', [$team->id, $prior]);
    $this->post($fillEndpoint)->assertRedirect(route('login'));
    $correctionEndpoint = route('payroll.correct-row', [$team->id, $prior, $row]);
    $this->patch($correctionEndpoint)->assertRedirect(route('login'));
    $teamAdmin = User::factory()->create();
    $team->members()->attach($teamAdmin, ['role' => TeamRole::Admin]);
    $this->actingAs($teamAdmin);
    $this->get(route('payroll.directory', ['payroll_team' => $team]))->assertForbidden();
    $this->patch($correctionEndpoint)->assertForbidden();
    $this->get(route('payroll.payslip', [$team->id, $prior, $row]))->assertForbidden();
    $this->post(route('payroll.download', [$team->id, $prior]))->assertForbidden();
    $this->post($fillEndpoint)->assertForbidden();

    auth()->guard('web')->logout();
    $this->post(route('login.store'), ['email' => $admin->email, 'password' => PayrollDemoSeeder::PASSWORD])
        ->assertRedirect(route('payroll.index', ['payroll_team' => $team]));

    $this->get(route('payroll.index', ['payroll_team' => $team]))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertInertia(fn ($page) => $page
            ->component('payroll/worksheet')->where('month', '2026-11')
            ->where('totals.headcount', 4)->where('totals.issues', 1)
            ->where('rows.0.delta', 0)->where('rows.1.delta', 20_000)
            ->where('rows.3.result.basic', null)
            ->where('rows.3.result.net', null));
});

it('lists worksheet employees in numeric code order and preserves leading zeros', function () {
    [$admin, , $draft] = seedPayroll();
    $codes = ['010', '002', 'EMP-010', 'EMP-2'];

    foreach ($draft->rows()->get() as $index => $row) {
        $row->update(['inputs' => [...$row->inputs, 'code' => $codes[$index]]]);
    }

    $rows = $this->actingAs($admin)
        ->get(route('payroll.index', ['payroll_team' => $admin->currentTeam, 'month' => '2026-11']))
        ->assertOk()->inertiaProps('rows');

    expect(array_map(fn (array $row): string => $row['inputs']['code'], $rows))->toBe(['002', '010', 'EMP-2', 'EMP-010']);
});

it('recalculates adjustments in exact sen, preserves employer contribution separation and requires re-verification', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $row = $draft->rows()->firstOrFail();
    $this->actingAs($admin);

    $data = [
        'revision' => $draft->revision,
        'adjustments' => [
            ['type' => 'bonus', 'amount' => '200.01'],
            ['type' => 'reimbursement', 'amount' => '10.09'],
            ['type' => 'unpaid_leave', 'amount' => '5.10', 'reason' => 'Reviewed fictional amount.'],
        ],
    ];

    $this->patch(route('payroll.adjustments', [$team->id, $draft, $row]), $data)->assertSessionHasNoErrors();
    $this->patch(route('payroll.adjustments', [$team->id, $draft, $row]), $data)->assertSessionHasErrors('run');
    $updatedRevision = $draft->refresh()->revision;
    $this->patch(route('payroll.adjustments', [$team->id, $draft, $row]), [...$data, 'revision' => $updatedRevision])->assertSessionHasNoErrors();
    expect($draft->refresh()->revision)->toBe($updatedRevision);

    $this->get(route('payroll.index', ['payroll_team' => $team]))->assertInertia(fn ($page) => $page
        ->where('rows.0.result.earnings', 415_001)->where('rows.0.result.reimbursements', 1_009)
        ->where('rows.0.result.deductions', 37_715)->where('rows.0.result.contributions', 47_145)
        ->where('rows.0.result.net', 378_295)->where('rows.0.result.estimated', true)
        ->where('rows.0.delta', 20_500)->where('totals.net', 1_078_885));

    $this->post(route('payroll.finalise', [$team->id, $draft]), ['revision' => $draft->revision, 'comparison_id' => $prior->id])
        ->assertSessionHasErrors('run');
    expect($draft->refresh()->finalised_at)->toBeNull();
    expect($draft->rows()->whereNotNull('result')->count())->toBe(0);
});

it('requires proration and distinguishes a missing statutory amount from verified zero', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $row = $draft->rows()->reorder('id', 'desc')->firstOrFail();
    $this->actingAs($admin);

    $this->post(route('payroll.finalise', [$team->id, $draft]), ['revision' => $draft->revision, 'comparison_id' => $prior->id])
        ->assertSessionHasErrors('run');
    expect($draft->rows()->whereNotNull('result')->count())->toBe(0);

    $this->patch(route('payroll.statutory', [$team->id, $draft, $row]), [
        'revision' => $draft->revision,
        'statutory' => ['pcb_employee' => ['basis' => 'verified', 'amount' => null, 'reason' => 'Checked.']],
    ])->assertSessionHasErrors('statutory.pcb_employee.amount');
    expect($row->refresh()->inputs['statutory'])->toBe([]);

    resolvePayrollJoiner($team, $draft);
    expect($row->refresh()->inputs['statutory']['pcb_employee']['sen'])->toBe(0);

    $request = ['revision' => $draft->refresh()->revision, 'comparison_id' => $prior->id];
    $this->post(route('payroll.finalise', [$team->id, $draft]), $request)->assertRedirect(route('payroll.index', ['payroll_team' => $team, 'month' => '2026-11']));
    $finalised = $draft->refresh()->finalised_at;
    $this->travel(1)->minute();
    $this->post(route('payroll.finalise', [$team->id, $draft]), $request)->assertRedirect(route('payroll.index', ['payroll_team' => $team, 'month' => '2026-11']));
    expect($draft->refresh()->finalised_at->equalTo($finalised))->toBeTrue();
    expect($row->refresh()->result['net'])->toBe(142_795);
    expect($row->result['estimated'])->toBeFalse();
});

it('creates a month once with recurring pay and statutory amounts from the latest earlier finalised payroll', function () {
    [$admin, $prior] = seedPayroll();
    $team = $admin->currentTeam;
    $this->actingAs($admin);

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-12'])->assertRedirect();
    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-12'])->assertRedirect();

    $runs = PayrollRun::query()->where('period', '2026-12-01')->get();
    expect($runs)->toHaveCount(1);
    $rows = $runs->sole()->rows;
    expect($rows)->toHaveCount(4);
    expect($rows[0]->inputs['recurring'][0]['label'])->toBe('Transport allowance');
    foreach ($rows as $row) {
        expect($row->inputs['adjustments'])->toBe([]);
    }
    expect($rows[0]->inputs['statutory']['epf_employee'])->toMatchArray([
        'sen' => 35_000,
        'stale' => false,
        'carried_from' => ['run_id' => $prior->id, 'month' => '2026-10'],
    ]);
    expect($rows[3]->inputs['statutory'])->toBe([]);

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-09'])->assertSessionHasNoErrors();
    $this->get(route('payroll.index', ['payroll_team' => $team, 'month' => '2026-09']))->assertInertia(fn ($page) => $page
        ->where('previous', null)->where('canFillMissingStatutory', false)->where('rows.0.inputs.statutory', []));
});

it('finalises unchanged carried amounts and uses a saved override in the following payroll', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $team = $admin->currentTeam;
    $employer = PayrollEmployer::factory()->for($team)->create();
    PayrollEmployee::factory()->recycle($employer)->create();
    $this->actingAs($admin);

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-10'])->assertSessionHasNoErrors();
    $october = $employer->runs()->where('period', '2026-10-01')->sole();
    $octoberRow = $october->rows()->sole();
    $this->patch(route('payroll.statutory', [$team->id, $october, $octoberRow]), [
        'revision' => $october->revision,
        'statutory' => [
            ...statutoryInput(),
            'eis_employer' => ['basis' => 'not_applicable'],
            'skbbk_employee' => ['basis' => 'verified', 'amount' => '25.00', 'reason' => 'Checked amount.'],
        ],
    ])->assertSessionHasNoErrors();
    $this->post(route('payroll.finalise', [$team->id, $october]), ['revision' => $october->refresh()->revision])->assertSessionHasNoErrors();

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-11'])->assertSessionHasNoErrors();
    $november = $employer->runs()->where('period', '2026-11-01')->sole();
    $this->get(route('payroll.index', ['payroll_team' => $team, 'month' => '2026-11']))->assertInertia(fn ($page) => $page
        ->where('rows.0.inputs.statutory.pcb_employee.sen', 0)
        ->where('rows.0.inputs.statutory.eis_employer.basis', 'not_applicable')
        ->where('rows.0.inputs.statutory.skbbk_employee.sen', 2_500)
        ->where('totals.issues', 0)->where('canFillMissingStatutory', false));
    $this->post(route('payroll.finalise', [$team->id, $november]), ['revision' => $november->revision, 'comparison_id' => $october->id])
        ->assertSessionHasNoErrors();
    expect($november->refresh()->finalised_by)->toBe($admin->id);
    expect($november->rows()->sole()->result['net'])->toBe(280_295);

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-12'])->assertSessionHasNoErrors();
    $december = $employer->runs()->where('period', '2026-12-01')->sole();
    $decemberRow = $december->rows()->sole();
    $this->patch(route('payroll.statutory', [$team->id, $december, $decemberRow]), [
        'revision' => $december->revision,
        'statutory' => ['epf_employee' => ['basis' => 'verified', 'amount' => '360.00', 'reason' => '']],
    ])->assertSessionHasNoErrors();
    expect($decemberRow->refresh()->inputs['statutory']['epf_employee'])->not->toHaveKey('carried_from');
    expect($decemberRow->inputs['statutory']['epf_employee']['reason'])->toBeNull();
    $this->post(route('payroll.finalise', [$team->id, $december]), ['revision' => $december->refresh()->revision, 'comparison_id' => $november->id])
        ->assertSessionHasNoErrors();

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2027-01'])->assertSessionHasNoErrors();
    $this->get(route('payroll.index', ['payroll_team' => $team, 'month' => '2027-01']))->assertInertia(fn ($page) => $page
        ->where('rows.0.inputs.statutory.epf_employee.sen', 36_000)
        ->where('rows.0.inputs.statutory.epf_employee.carried_from.run_id', $december->id));
});

it('requires review when current pay changes or earlier payroll included a bonus or proration', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $this->actingAs($admin);
    resolvePayrollJoiner($team, $draft);
    $this->post(route('payroll.finalise', [$team->id, $draft]), ['revision' => $draft->refresh()->revision, 'comparison_id' => $prior->id])
        ->assertSessionHasNoErrors();

    $employees = $team->payrollEmployer->employees()->orderBy('id')->get();
    $employees[0]->update(['salary_sen' => 400_000]);
    $employees[2]->update(['ends_on' => '2026-12-15']);
    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-12'])->assertSessionHasNoErrors();
    $december = $team->payrollEmployer->runs()->where('period', '2026-12-01')->sole();

    $this->get(route('payroll.index', ['payroll_team' => $team, 'month' => '2026-12']))->assertInertia(fn ($page) => $page
        ->where('totals.issues', 4)
        ->where('rows.0.inputs.statutory.epf_employee.stale', true)
        ->where('rows.1.inputs.statutory.epf_employee.stale', true)
        ->where('rows.2.inputs.statutory.epf_employee.stale', true)
        ->where('rows.2.inputs.partial_month', true)
        ->where('rows.3.inputs.statutory.epf_employee.stale', true)
        ->where('rows.3.inputs.partial_month', false));
    $this->post(route('payroll.finalise', [$team->id, $december]), ['revision' => $december->revision, 'comparison_id' => $draft->id])
        ->assertSessionHasErrors('run');
    expect($december->refresh()->finalised_at)->toBeNull();
});

it('fills only missing statutory amounts in an open draft and guards against stale requests', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $row = $draft->rows()->get()[1];
    $row->update(['inputs' => [...$row->inputs, 'statutory' => []]]);
    $this->actingAs($admin);
    $this->patch(route('payroll.statutory', [$team->id, $draft, $row]), [
        'revision' => $draft->revision,
        'statutory' => [
            'epf_employee' => ['basis' => 'verified', 'amount' => '0.00', 'reason' => 'Checked zero amount.'],
            'pcb_employee' => ['basis' => 'not_applicable'],
        ],
    ])->assertSessionHasNoErrors();
    $saved = $row->refresh()->inputs['statutory'];
    $revision = $draft->refresh()->revision;
    $endpoint = route('payroll.carry-forward', [$team->id, $draft]);
    $request = ['revision' => $revision, 'source_id' => $prior->id];
    $worksheet = route('payroll.index', ['payroll_team' => $team, 'month' => '2026-11']);

    $this->get($worksheet)->assertInertia(fn ($page) => $page->where('canFillMissingStatutory', true));
    $this->from($worksheet)->post($endpoint, [])->assertSessionHasErrors(['revision', 'source_id']);
    $this->from($worksheet)->post($endpoint, [...$request, 'source_id' => $draft->id])->assertSessionHasErrors('run');
    $this->post(route('payroll.carry-forward', [$team->id, $prior]), $request)->assertSessionHasErrors('run');
    expect($row->refresh()->inputs['statutory'])->toBe($saved);
    expect($draft->refresh()->revision)->toBe($revision);

    $this->from($worksheet)->post($endpoint, $request)->assertRedirect($worksheet)->assertSessionHasNoErrors();
    expect($draft->refresh()->revision)->toBe($revision + 1);
    $filled = $row->refresh()->inputs['statutory'];
    expect($filled)->toMatchArray($saved);
    expect($filled['epf_employer'])->toMatchArray([
        'sen' => 41_000,
        'stale' => true,
        'carried_from' => ['run_id' => $prior->id, 'month' => '2026-10'],
    ]);
    $this->get($worksheet)->assertInertia(fn ($page) => $page->where('canFillMissingStatutory', false));
    $this->post($endpoint, $request)->assertSessionHasErrors('run');
    $this->from($worksheet)->post($endpoint, [...$request, 'revision' => $revision + 1])->assertSessionHasNoErrors();
    expect($draft->refresh()->revision)->toBe($revision + 1);

    $this->delete(route('payroll.destroy', [$team->id, $prior]), [
        'revision' => $prior->revision, 'finalised' => true,
    ])->assertSessionHasNoErrors();
    $this->from($worksheet)->post($endpoint, [...$request, 'revision' => $revision + 1])
        ->assertSessionHasErrors(['run' => 'The source payroll changed. Review the latest worksheet before filling amounts.']);
    expect($row->refresh()->inputs['statutory'])->toBe($filled);
});

it('accepts inapplicable entries without reasons and verifies optional employee deductions', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $row = $draft->rows()->firstOrFail();
    $this->actingAs($admin);
    $endpoint = route('payroll.statutory', [$team->id, $draft, $row]);

    $this->patch($endpoint, [
        'revision' => $draft->revision,
        'statutory' => ['skbbk_employee' => ['basis' => '']],
    ])->assertSessionHasErrors(['statutory.skbbk_employee.basis' => 'Select a basis.']);
    $this->patch($endpoint, [
        'revision' => $draft->revision,
        'statutory' => ['skbbk_employee' => ['basis' => 'verified']],
    ])->assertSessionHasErrors([
        'statutory.skbbk_employee.amount' => 'Enter the verified amount, including 0.00 if applicable.',
    ]);

    $this->patch($endpoint, [
        'revision' => $draft->revision,
        'statutory' => [
            'epf_employee' => ['basis' => 'not_applicable'],
            'pcb_employee' => ['basis' => 'verified', 'amount' => '12.34', 'reason' => 'Verified for the month.'],
            'skbbk_employee' => ['basis' => 'verified', 'amount' => '25.00'],
        ],
    ])->assertSessionHasNoErrors();
    expect($row->refresh()->inputs['statutory']['epf_employee']['reason'])->toBeNull();
    expect($row->inputs['statutory']['pcb_employee']['reason'])->toBe('Verified for the month.');
    expect($row->inputs['statutory']['skbbk_employee']['reason'])->toBeNull();
    $before = $this->get(route('payroll.index', ['payroll_team' => $team, 'month' => '2026-11']))->inertiaProps('rows.0.result');
    expect($before['net'])->toBe(389_061);

    $this->patch($endpoint, [
        'revision' => $draft->refresh()->revision,
        'statutory' => ['pcb_employee' => ['basis' => 'not_applicable']],
    ])->assertSessionHasNoErrors();
    resolvePayrollJoiner($team, $draft);
    $this->post(route('payroll.finalise', [$team->id, $draft]), [
        'revision' => $draft->refresh()->revision, 'comparison_id' => $prior->id,
    ])->assertSessionHasNoErrors();

    expect($row->refresh()->result['net'])->toBe(390_295);
    expect($row->result['deductions'])->toBe(4_705);
    expect($row->result['contributions'])->toBe(47_145);
    $payslip = $this->get(route('payroll.payslip', [$team->id, $draft, $row]))->assertOk()->inertiaProps('result.items');
    expect(array_column($payslip, 'sen', 'key'))->toHaveKey('skbbk_employee', 2_500)->not->toHaveKey('pcb_employee');
});

it('includes saved payroll items with their notes and amounts in the finalised payslip', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $row = $draft->rows()->firstOrFail();
    $this->actingAs($admin);

    $this->patch(route('payroll.adjustments', [$team->id, $draft, $row]), [
        'revision' => $draft->revision,
        'adjustments' => [
            ['type' => 'addition', 'label' => 'Commission', 'amount' => '250.00', 'reason' => 'November sales'],
            ['type' => 'overtime', 'amount' => '75.50', 'reason' => '3 hours'],
            ['type' => 'deduction', 'label' => 'Late arrival', 'amount' => '12.00', 'reason' => '20 minutes'],
            ['type' => 'unpaid_leave', 'amount' => '109.62', 'reason' => '1.5 Days'],
            ['type' => 'deduction', 'label' => 'Advance repayment', 'amount' => '15.00'],
            ['type' => 'reimbursement', 'label' => 'Equipment reimbursement', 'amount' => '85.00', 'reason' => 'Keyboard purchase'],
        ],
    ])->assertSessionHasNoErrors();
    $this->patch(route('payroll.statutory', [$team->id, $draft, $row]), [
        'revision' => $draft->refresh()->revision,
        'statutory' => statutoryInput(),
    ])->assertSessionHasNoErrors();
    resolvePayrollJoiner($team, $draft);
    $this->post(route('payroll.finalise', [$team->id, $draft]), [
        'revision' => $draft->refresh()->revision,
        'comparison_id' => $prior->id,
    ])->assertSessionHasNoErrors();

    $items = $this->get(route('payroll.payslip', [$team->id, $draft, $row]))
        ->assertOk()->inertiaProps('result.items');

    $items = array_column($items, null, 'label');
    expect($items['Commission'])->toMatchArray(['bucket' => 'earnings', 'detail' => 'November sales', 'sen' => 25_000]);
    expect($items['Overtime'])->toMatchArray(['bucket' => 'earnings', 'detail' => '3 hours', 'sen' => 7_550]);
    expect($items['Late arrival'])->toMatchArray(['bucket' => 'deductions', 'detail' => '20 minutes', 'sen' => 1_200]);
    expect($items['Unpaid leave'])->toMatchArray(['bucket' => 'deductions', 'detail' => '1.5 Days', 'sen' => 10_962]);
    expect($items['Advance repayment'])->toMatchArray(['bucket' => 'deductions', 'sen' => 1_500])->not->toHaveKey('detail');
    expect($items['Equipment reimbursement'])->toMatchArray(['bucket' => 'reimbursements', 'detail' => 'Keyboard purchase', 'sen' => 8_500]);
    expect($items['Transport allowance'])->toMatchArray(['bucket' => 'earnings', 'sen' => 15_000]);
    expect($items['EPF employee'])->not->toHaveKey('detail');
});

it('exports stable finalised amounts and leading zeros without reflecting later employee edits', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $this->actingAs($admin);
    resolvePayrollJoiner($team, $draft);
    $this->post(route('payroll.finalise', [$team->id, $draft]), ['revision' => $draft->refresh()->revision, 'comparison_id' => $prior->id])
        ->assertSessionHasNoErrors();

    $row = $draft->rows()->firstOrFail();
    $employee = PayrollEmployee::query()->findOrFail($row->payroll_employee_id);
    $employee->update(['name' => 'Changed in directory', 'salary_sen' => 6_500_000, 'beneficiary' => null]);
    $team->payrollEmployer()->firstOrFail()->update(['name' => 'A new company name']);

    $this->get(route('payroll.payslip', [$team->id, $draft, $row]))->assertInertia(fn ($page) => $page
        ->component('payroll/payslip')->where('employee.name', 'Nur Aina Salleh')
        ->where('employer.name', 'Pandan Studio Sdn. Bhd.')->where('result.net', 357_795));
    $batch = $this->get(route('payroll.payment', [$team->id, $draft]))->assertOk()->inertiaProps('batch');
    expect($batch['total'])->toBe(1_201_180);
    expect($batch['recipients'][0]['account'])->toBe('•••• 0001');
    expect($batch['recipients'][0])->not->toHaveKey('beneficiary');
    expect($row->getRawOriginal('beneficiary'))->not->toContain('000012340001', 'DEMO-0001');

    $data = ['payment_date' => '2026-11-30', 'batch_version' => $batch['version']];
    $first = $this->post(route('payroll.download', [$team->id, $draft]), $data)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    $second = $this->post(route('payroll.download', [$team->id, $draft]), $data)->assertOk();
    expect($first->getContent())->toBe($second->getContent());
    $lines = payrollCsvRows($first->getContent());
    expect(array_column($lines, 6, 2))->toBe(['EMP-001' => '3577.95', 'EMP-002' => '4027.95', 'EMP-003' => '2977.95', 'EMP-004' => '1427.95']);
    expect($lines['EMP-001'][5])->toBe('000012340001');
    $this->assertDatabaseCount('payroll_runs', 2);
    $this->assertDatabaseCount('payroll_export_events', 2);
    $this->assertDatabaseHas('payroll_export_events', ['actor_id' => $admin->id, 'checksum' => hash('sha256', $first->getContent())]);
});

it('applies a correction to just one finalised record and refreshes its payslip and payment preview', function () {
    [$admin, $run] = seedPayroll();
    $team = $admin->currentTeam;
    [$row, $other] = $run->rows;
    $otherBefore = $other->getRawOriginal();
    $finalisedAt = $run->finalised_at;
    $publishedNet = $row->result['net'];
    $worksheet = route('payroll.index', ['payroll_team' => $team, 'month' => '2026-10']);
    $payslip = route('payroll.payslip', [$team->id, $run, $row]);
    $payment = route('payroll.payment', [$team->id, $run]);
    $correction = route('payroll.correct-row', [$team->id, $run, $row]);
    $adjustments = [['type' => 'bonus', 'amount' => '100.00']];
    $this->actingAs($admin)->from($worksheet);
    $oldBatch = $this->get($payment)->inertiaProps('batch');

    $this->patch($correction, ['action' => 'start', 'revision' => $run->revision])->assertSessionHasNoErrors();
    $this->patch(route('payroll.adjustments', [$team->id, $run, $other]), [
        'revision' => $run->refresh()->revision, 'adjustments' => $adjustments,
    ])->assertSessionHasErrors('run');
    $this->patch(route('payroll.adjustments', [$team->id, $run, $row]), [
        'revision' => $run->revision, 'adjustments' => $adjustments,
    ])->assertSessionHasNoErrors();
    $this->patch($correction, ['action' => 'apply', 'revision' => $run->revision])->assertSessionHasErrors('run');
    $this->patch($correction, ['action' => 'apply', 'revision' => $run->refresh()->revision])->assertSessionHasErrors('run');
    $this->get($worksheet)->assertInertia(fn ($page) => $page
        ->where('rows.0.result.net', $publishedNet)
        ->where('rows.0.correction.inputs.adjustments.0.sen', 10_000)
        ->where('rows.1.correction', null));
    $this->get($payslip)->assertInertia(fn ($page) => $page->where('result.net', $publishedNet));
    expect($this->get($payment)->inertiaProps('batch')['version'])->toBe($oldBatch['version']);

    $reviews = array_map(fn (array $review): array => [
        'basis' => $review['basis'],
        'amount' => $review['basis'] === 'verified' ? PayrollCalculator::decimal($review['sen']) : null,
        'reason' => 'Reverified after the bonus correction.',
    ], $row->inputs['statutory']);
    $this->patch(route('payroll.statutory', [$team->id, $run, $row]), [
        'revision' => $run->revision, 'statutory' => $reviews,
    ])->assertSessionHasNoErrors();
    $this->patch($correction, ['action' => 'apply', 'revision' => $run->refresh()->revision])->assertSessionHasNoErrors();

    expect($run->refresh()->finalised_at->equalTo($finalisedAt))->toBeTrue();
    expect($other->refresh()->getRawOriginal())->toBe($otherBefore);
    $this->get($worksheet)->assertInertia(fn ($page) => $page
        ->where('rows.0.correction', null)
        ->where('totals.net', $oldBatch['total'] + 10_000));
    $this->get($payslip)->assertInertia(fn ($page) => $page->where('result.net', $publishedNet + 10_000));
    $download = route('payroll.download', [$team->id, $run]);
    $this->post($download, ['payment_date' => '2026-10-31', 'batch_version' => $oldBatch['version']])
        ->assertSessionHasErrors('batch');
    $newBatch = $this->get($payment)->inertiaProps('batch');
    expect($newBatch['total'])->toBe($oldBatch['total'] + 10_000);
    $preview = $this->post($download, ['payment_date' => '2026-10-31', 'batch_version' => $newBatch['version']])->assertOk();
    expect(payrollCsvRows($preview->getContent())['EMP-001'][6])->toBe(PayrollCalculator::decimal($publishedNet + 10_000));
});

it('discards a correction without writing its saved edits to the finalised record', function () {
    [$admin, $run, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $row = $run->rows()->firstOrFail();
    $published = $row->only(['inputs', 'result']);
    $endpoint = route('payroll.correct-row', [$team->id, $run, $row]);
    $this->actingAs($admin);
    $this->patch(route('payroll.correct-row', [$team->id, $draft, $draft->rows()->firstOrFail()]), [
        'action' => 'start', 'revision' => $draft->revision,
    ])->assertNotFound();
    $this->patch($endpoint, ['action' => 'start', 'revision' => $run->revision])->assertSessionHasNoErrors();
    $this->patch(route('payroll.adjustments', [$team->id, $run, $row]), [
        'revision' => $run->refresh()->revision,
        'adjustments' => [['type' => 'bonus', 'amount' => '100.00']],
    ])->assertSessionHasNoErrors();

    $this->patch($endpoint, ['action' => 'discard', 'revision' => $run->refresh()->revision])->assertSessionHasNoErrors();

    expect($row->refresh()->only(['inputs', 'result']))->toBe($published);
    expect($row->correction_inputs)->toBeNull();
});

it('exports bank transfers while showing separate payments and audits added beneficiary details', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $this->actingAs($admin);
    resolvePayrollJoiner($team, $draft);
    $missing = $draft->rows()->firstOrFail();
    $zero = $draft->rows()->skip(1)->firstOrFail();
    $missing->update(['beneficiary' => null]);
    $this->patch(route('payroll.adjustments', [$team->id, $draft, $zero]), [
        'revision' => $draft->refresh()->revision,
        'adjustments' => [['type' => 'deduction', 'label' => 'Fictional offset', 'amount' => '3827.95']],
    ])->assertSessionHasNoErrors();
    $this->patch(route('payroll.statutory', [$team->id, $draft, $zero]), [
        'revision' => $draft->refresh()->revision,
        'statutory' => statutoryInput(),
    ])->assertSessionHasNoErrors();
    $this->post(route('payroll.finalise', [$team->id, $draft]), ['revision' => $draft->refresh()->revision, 'comparison_id' => $prior->id])
        ->assertSessionHasNoErrors();

    $batch = $this->get(route('payroll.payment', [$team->id, $draft]))->inertiaProps('batch');
    expect($batch['excluded'])->toBe(['Daniel Wong']);
    expect($batch['outsideTransfers'])->toBe([
        ['row_id' => $missing->id, 'code' => 'EMP-001', 'name' => 'Nur Aina Salleh', 'net' => 357_795],
    ]);
    expect($batch['outsideTransferTotal'])->toBe(357_795);
    expect($batch['total'])->toBe(440_590);
    $payment = ['payment_date' => '2026-11-30', 'batch_version' => $batch['version']];
    $preview = $this->post(route('payroll.download', [$team->id, $draft]), $payment)->assertOk();
    expect(array_keys(payrollCsvRows($preview->getContent())))->toBe(['EMP-003', 'EMP-004']);
    $this->assertDatabaseCount('payroll_export_events', 1);

    $beneficiary = ['name' => '=1+1', 'bank' => 'CIMB Bank', 'account' => '000012340000', 'id_type' => 'Demo', 'id_number' => '000009'];
    $this->post(route('payroll.correct', [$team->id, $draft, $missing]), [
        ...$payment, 'beneficiary' => $beneficiary, 'reason' => 'Client confirmed replacement details.',
    ])->assertSessionHasNoErrors();
    expect($missing->refresh()->beneficiary)->toBeNull();
    $correction = DB::table('payroll_beneficiary_corrections')->sole();
    expect((int) $correction->actor_id)->toBe($admin->id);
    expect(Crypt::decrypt($correction->before))->toBeNull();
    expect(Crypt::decrypt($correction->after))->toEqual($beneficiary);

    $this->post(route('payroll.download', [$team->id, $draft]), $payment)->assertSessionHasErrors('batch');
    $batch = $this->get(route('payroll.payment', [$team->id, $draft]))->inertiaProps('batch');
    expect($batch['outsideTransfers'])->toBeEmpty();
    expect($batch['total'])->toBe(798_385);
    $export = $this->post(route('payroll.download', [$team->id, $draft]), [...$payment, 'batch_version' => $batch['version']])->assertOk();
    $rows = payrollCsvRows($export->getContent());
    expect($rows)->toHaveCount(3)->not->toHaveKey('EMP-002');
    expect($rows['EMP-001'][3])->toBe("'=1+1");
    expect($rows['EMP-001'][5])->toBe('000012340000');
});

it('finalises and issues a payslip when the only employee has no bank account', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $team = $admin->currentTeam;
    PayrollEmployer::factory()->for($team)->create();
    $this->actingAs($admin);

    $this->post(route('payroll.employees.store', ['payroll_team' => $team]), [
        'code' => 'EMP-001',
        'name' => 'Mira Liew',
        'starts_on' => '2026-12-01',
        'salary' => '4200.00',
        'recurring' => [],
    ])->assertSessionHasNoErrors();
    $this->get(route('payroll.directory', ['payroll_team' => $team]))->assertInertia(fn ($page) => $page
        ->where('employees.0.bank', null)->where('employees.0.account', null));

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-12'])->assertSessionHasNoErrors();
    $run = PayrollRun::query()->sole();
    $row = $run->rows()->sole();
    $this->patch(route('payroll.statutory', [$team->id, $run, $row]), [
        'revision' => $run->revision,
        'statutory' => array_fill_keys(array_keys(PayrollCalculator::STATUTORY), ['basis' => 'not_applicable']),
    ])->assertSessionHasNoErrors();
    $this->post(route('payroll.finalise', [$team->id, $run]), ['revision' => $run->refresh()->revision])
        ->assertSessionHasNoErrors();

    $this->get(route('payroll.payslip', [$team->id, $run, $row]))->assertOk();
    $batch = $this->get(route('payroll.payment', [$team->id, $run]))->inertiaProps('batch');
    expect($batch['recipients'])->toBeEmpty();
    expect($batch['total'])->toBe(0);
    expect($batch['outsideTransferTotal'])->toBe(420_000);
    expect($batch['outsideTransfers'][0]['name'])->toBe('Mira Liew');
    $this->post(route('payroll.download', [$team->id, $run]), [
        'payment_date' => '2026-12-31',
        'batch_version' => $batch['version'],
    ])->assertSessionHasErrors(['batch' => 'No bank transfers to download.']);
    $this->assertDatabaseCount('payroll_export_events', 0);
});

it('rejects negative pay even when all amounts are verified', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $this->actingAs($admin);
    resolvePayrollJoiner($team, $draft);
    $row = $draft->rows()->firstOrFail();
    $this->patch(route('payroll.adjustments', [$team->id, $draft, $row]), [
        'revision' => $draft->refresh()->revision,
        'adjustments' => [['type' => 'deduction', 'label' => 'Fictional excess', 'amount' => '4500.00']],
    ])->assertSessionHasNoErrors();
    $this->patch(route('payroll.statutory', [$team->id, $draft, $row]), [
        'revision' => $draft->refresh()->revision, 'statutory' => statutoryInput(),
    ])->assertSessionHasNoErrors();
    $this->post(route('payroll.finalise', [$team->id, $draft]), ['revision' => $draft->refresh()->revision, 'comparison_id' => $prior->id])
        ->assertSessionHasErrors('run');
    expect($draft->refresh()->finalised_at)->toBeNull();
});

it('serializes simultaneous finalisation attempts against the same sqlite run', function () {
    $file = tempnam(sys_get_temp_dir(), 'payroll-race-');
    $release = $file.'.release';
    $env = [
        'APP_ENV' => 'testing',
        'APP_KEY' => config('app.key'),
        'DB_CONNECTION' => 'sqlite',
        'DB_DATABASE' => $file,
        'DB_URL' => false,
    ];
    $boot = <<<'CODE'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $payroll = $app->make(App\Actions\Payroll\ManagePayroll::class);
        CODE;
    $setup = new Process([PHP_BINARY, '-r', $boot.<<<'CODE'

        Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        $team = App\Models\Team::factory()->create();
        $employer = App\Models\PayrollEmployer::factory()->for($team)->create();
        App\Models\PayrollEmployee::factory()->create(['payroll_employer_id' => $employer->id]);
        $run = $payroll->create($team, '2026-11-01');
        $payroll->revise($team, $run->id, $run->rows()->sole()->id, 0, fn ($inputs) =>
            [...$inputs, 'statutory' => Database\Seeders\PayrollDemoSeeder::fictionalStatutory(1)]
        );
        CODE], base_path(), $env, timeout: 15);

    $finalise = <<<'CODE'

        $run = $payroll->finalise($team, 1, 1, (int) $argv[1], null);
        echo $run->finalised_by.':'.$run->finalised_at->toISOString();
        CODE;
    $first = new Process([PHP_BINARY, '-r', $boot.<<<'CODE'

        $team = App\Models\Team::query()->sole();
        $payroll->locked($team, function () use ($team, $payroll, $argv) {
            echo "locked\n";
            $deadline = microtime(true) + 8;
            while (! is_file($argv[2]) && microtime(true) < $deadline) {
                usleep(20_000);
            }
        CODE.$finalise.'
        });', '11', $release], base_path(), $env, timeout: 15);
    $second = new Process([PHP_BINARY, '-r', $boot.<<<'CODE'

        $team = App\Models\Team::query()->sole();
        echo "started\n";
        CODE.$finalise, '12'], base_path(), $env, timeout: 15);

    try {
        $setup->mustRun();
        $first->start();
        expect($first->waitUntil(fn ($type, $output): bool => str_contains($output, 'locked')))->toBeTrue();
        $second->start();
        expect($second->waitUntil(fn ($type, $output): bool => str_contains($output, 'started')))->toBeTrue();
        touch($release);
        expect($first->wait())->toBe(0);
        expect($second->wait())->toBe(0);

        $firstResult = trim(explode("\n", $first->getOutput())[1]);
        $secondResult = trim(explode("\n", $second->getOutput())[1]);
        expect($firstResult)->toStartWith('11:')->toBe($secondResult);
    } finally {
        $first->stop();
        $second->stop();
        foreach ([$release, $file, $file.'-wal', $file.'-shm', $file.'-journal'] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
});

it('maintains employee settings privately and rolls back worksheet creation for an empty month', function () {
    [$admin] = seedPayroll();
    $team = $admin->currentTeam;
    $this->actingAs($admin);
    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2020-01'])->assertSessionHasErrors('month');
    $this->assertDatabaseMissing('payroll_runs', ['period' => '2020-01-01']);

    $data = [
        'code' => 'EMP-005',
        'name' => 'Mira Liew',
        'starts_on' => '2026-12-01',
        'ends_on' => null,
        'salary' => '4200.10',
        'recurring' => [['type' => 'addition', 'label' => 'Travel allowance', 'amount' => '40.01']],
        'beneficiary' => [
            'name' => 'Mira Liew',
            'bank' => 'Public Bank',
            'account' => '001234567890',
            'id_type' => 'Demo ID',
            'id_number' => '0000123',
        ],
    ];
    $wrongAccount = [...$data['beneficiary'], 'account' => 'ABC'];
    $this->post(route('payroll.employees.store', ['payroll_team' => $team]), [...$data, 'beneficiary' => $wrongAccount])
        ->assertSessionHasErrors('beneficiary.account')->assertSessionMissing('_old_input.beneficiary');

    $this->post(route('payroll.employees.store', ['payroll_team' => $team]), $data)->assertSessionHasNoErrors();
    $employee = PayrollEmployee::query()->where('code', 'EMP-005')->sole();
    expect($employee->getRawOriginal('beneficiary'))->not->toContain('001234567890', '0000123');
    $this->get(route('payroll.directory', ['payroll_team' => $team]))->assertInertia(fn ($page) => $page
        ->component('payroll/directory')->where('employees.4.account', '•••• 7890')->missing('employees.4.beneficiary'));

    $this->put(route('payroll.employees.update', [$team->id, $employee]), [...$data, 'salary' => '4400.12', 'beneficiary' => null])
        ->assertSessionHasNoErrors();
    expect($employee->refresh()->beneficiary['id_number'])->toBe('0000123');

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => '2026-12'])->assertSessionHasNoErrors();
    $run = PayrollRun::query()->where('period', '2026-12-01')->sole();
    $inputs = $run->rows()->where('payroll_employee_id', $employee->id)->sole()->inputs;
    expect($inputs['salary_sen'])->toBe(440_012);
    expect($inputs['recurring'][0]['sen'])->toBe(4_001);
});

it('keeps employer details, employee codes and worksheet months separate when switching teams', function () {
    [$admin, , $teamARun] = seedPayroll();
    $teamA = $admin->currentTeam;
    $teamB = Team::factory()->create(['name' => 'Team B']);
    $teamB->members()->attach($admin, ['role' => TeamRole::Owner]);
    $employee = [
        'code' => 'EMP-001',
        'name' => 'Team B Employee',
        'starts_on' => '2026-01-01',
        'salary' => '4000.00',
        'recurring' => [],
    ];

    $this->actingAs($admin)
        ->post(route('teams.switch', $teamB), ['payroll' => true])
        ->assertRedirect(route('payroll.index', ['payroll_team' => $teamB]));
    $this->get(route('payroll.index', ['payroll_team' => $teamB]))
        ->assertInertia(fn ($page) => $page
            ->where('payrollTeam.id', $teamB->id)
            ->where('employer', null)
            ->where('run', null)
            ->has('rows', 0));

    $this->put(route('payroll.employer', ['payroll_team' => $teamB]), [
        'name' => 'Team B Employer',
        'work_location' => 'Kuching',
        'jurisdiction' => 'Sarawak',
        'team_id' => $teamA->id,
    ])->assertSessionHasNoErrors();
    $this->post(route('payroll.employees.store', ['payroll_team' => $teamB]), $employee)->assertSessionHasNoErrors();
    $this->post(route('payroll.store', ['payroll_team' => $teamB]), ['month' => '2026-11'])->assertSessionHasNoErrors();

    $employerB = $teamB->payrollEmployer()->firstOrFail();
    $this->assertDatabaseHas('payroll_employees', [
        'payroll_employer_id' => $employerB->id,
        'code' => 'EMP-001',
        'name' => 'Team B Employee',
    ]);
    $this->get(route('payroll.directory', ['payroll_team' => $teamB]))->assertInertia(fn ($page) => $page
        ->where('employer.name', 'Team B Employer')
        ->has('employees', 1)
        ->where('employees.0.name', 'Team B Employee'));
    $this->get(route('payroll.index', ['payroll_team' => $teamB]))->assertInertia(fn ($page) => $page
        ->where('run.id', $employerB->runs()->sole()->id)
        ->where('previous', null)
        ->has('months', 1)
        ->has('rows', 1)
        ->where('rows.0.inputs.name', 'Team B Employee'));
    $this->get(route('payroll.directory', ['payroll_team' => $teamA]))->assertInertia(fn ($page) => $page
        ->where('payrollTeam.id', $teamA->id)
        ->has('employees', 4)
        ->where('employees.0.name', 'Nur Aina Salleh'));
    expect($admin->refresh()->current_team_id)->toBe($teamB->id);

    $this->post(route('teams.switch', $teamA), ['payroll' => true])
        ->assertRedirect(route('payroll.index', ['payroll_team' => $teamA]));
    $this->get(route('payroll.index', ['payroll_team' => $teamA]))->assertInertia(fn ($page) => $page
        ->where('payrollTeam.id', $teamA->id)
        ->where('employer.name', 'Pandan Studio Sdn. Bhd.')
        ->where('run.id', $teamARun->id)
        ->has('rows', 4)
        ->where('rows.0.inputs.name', 'Nur Aina Salleh'));
});

it('returns 404 for another teams payroll records even when the administrator belongs to both teams', function () {
    [$admin, $finalised, $draft] = seedPayroll();
    $team = Team::factory()->create();
    $team->members()->attach($admin, ['role' => TeamRole::Admin]);
    PayrollEmployer::factory()->for($team)->create();
    $row = $finalised->rows()->firstOrFail();
    $draftRow = $draft->rows()->firstOrFail();
    $originalRevision = $draft->revision;
    $payment = ['payment_date' => '2026-10-31', 'batch_version' => str_repeat('0', 64)];

    $this->actingAs($admin);
    $this->get(route('payroll.directory', ['payroll_team' => $team]))->assertOk();
    $this->get(route('payroll.payslip', [$team->id, $finalised, $row]))->assertNotFound();
    $this->get(route('payroll.payment', [$team->id, $finalised]))->assertNotFound();
    $this->patch(route('payroll.correct-row', [$team->id, $finalised, $row]), [
        'action' => 'start', 'revision' => $finalised->revision,
    ])->assertNotFound();
    $this->post(route('payroll.download', [$team->id, $finalised]), $payment)->assertNotFound();
    $this->post(route('payroll.correct', [$team->id, $finalised, $row]), [
        ...$payment,
        'reason' => 'Bank details reviewed.',
        'beneficiary' => $row->beneficiary,
    ])->assertNotFound();
    $this->put(route('payroll.employees.update', [$team->id, $row->payroll_employee_id]), [])->assertNotFound();
    $this->patch(route('payroll.adjustments', [$team->id, $draft, $draftRow]), [
        'revision' => $draft->revision,
        'adjustments' => [],
    ])->assertNotFound();
    $this->patch(route('payroll.statutory', [$team->id, $draft, $draftRow]), [
        'revision' => $draft->revision,
        'statutory' => statutoryInput(),
    ])->assertNotFound();
    $this->post(route('payroll.finalise', [$team->id, $draft]), ['revision' => $draft->revision])->assertNotFound();
    $this->post(route('payroll.carry-forward', [$team->id, $draft]), ['revision' => $draft->revision, 'source_id' => $finalised->id])->assertNotFound();
    $this->delete(route('payroll.destroy', [$team->id, $draft]), [
        'revision' => $draft->revision,
        'finalised' => false,
    ])->assertNotFound();

    expect($draft->refresh()->finalised_at)->toBeNull();
    expect($draft->trashed())->toBeFalse();
    expect($draft->revision)->toBe($originalRevision);
    $this->assertDatabaseCount('payroll_export_events', 0);
    $this->assertDatabaseCount('payroll_beneficiary_corrections', 0);
});

it('forbids a payroll administrator from opening a team they cannot administer', function (?TeamRole $role) {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $team = Team::factory()->create();

    if ($role !== null) {
        $team->members()->attach($admin, ['role' => $role]);
    }

    $this->actingAs($admin)
        ->get(route('payroll.index', ['payroll_team' => $team]))
        ->assertForbidden();
})->with(['outside the team' => [null], 'ordinary team member' => [TeamRole::Member]]);

it('preserves legacy payroll records without exposing them in a team', function () {
    $admin = User::factory()->create(['is_payroll_admin' => true]);
    $legacyEmployer = PayrollEmployer::factory()->create(['team_id' => null]);
    PayrollEmployee::factory()->create(['payroll_employer_id' => $legacyEmployer->id]);
    $team = $admin->currentTeam;

    $this->actingAs($admin)->get(route('payroll.directory', ['payroll_team' => $team]))
        ->assertInertia(fn ($page) => $page->where('employer', null)->has('employees', 0));

    $this->assertDatabaseHas('payroll_employers', ['id' => $legacyEmployer->id, 'team_id' => null]);
});

it('only shares payroll validation errors with the team that generated them', function (bool $sameTeam) {
    [$admin, $prior, $draft] = seedPayroll();
    $teamA = $admin->currentTeam;
    $teamB = Team::factory()->create();
    $teamB->members()->attach($admin, ['role' => TeamRole::Owner]);

    $this->actingAs($admin)->post(route('payroll.finalise', [$teamA->id, $draft]), [
        'revision' => $draft->revision,
        'comparison_id' => $prior->id,
    ])->assertSessionHasErrors('run')->assertSessionHas('payroll_error_team_id', $teamA->id);

    $team = $sameTeam ? $teamA : $teamB;
    $response = $this->withCookie(config('session.cookie'), session()->getId())
        ->get(route('payroll.index', ['payroll_team' => $team]));
    $response->assertInertia(fn ($page) => $sameTeam
        ? $page->where('errors.run', fn (string $message) => str_contains($message, 'Ethan anak Jali'))
        : $page->missing('errors.run'));
})->with(['same team' => true, 'different team' => false]);

it('deletes a draft from the worksheet and allows the same month to be started again', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $month = substr($draft->period, 0, 7);
    $worksheet = route('payroll.index', ['payroll_team' => $team, 'month' => $month]);

    $this->actingAs($admin)->delete(route('payroll.destroy', [$team->id, $draft]), [
        'revision' => $draft->revision,
        'finalised' => false,
    ])->assertRedirect($worksheet);

    $this->assertSoftDeleted($draft);
    $this->assertNotSoftDeleted($prior);
    $this->get($worksheet)->assertInertia(fn ($page) => $page
        ->where('run', null)
        ->has('rows', 0)
        ->has('months', 1));

    $this->post(route('payroll.store', ['payroll_team' => $team]), ['month' => $month])->assertRedirect($worksheet);
    $replacement = $team->payrollEmployer()->firstOrFail()->runs()->where('period', $draft->period)->sole();
    expect($replacement->id)->not->toBe($draft->id);
    expect($replacement->rows()->count())->toBe(4);
});

it('removes a finalised payroll from its payment and payslip routes while retaining the audit records', function () {
    [$admin, $prior, $draft] = seedPayroll();
    $team = $admin->currentTeam;
    $row = $prior->rows()->firstOrFail();
    $month = substr($prior->period, 0, 7);
    $payment = route('payroll.payment', [$team->id, $prior]);
    $export = route('payroll.download', [$team->id, $prior]);

    $batch = $this->actingAs($admin)->get($payment)->assertOk()->inertiaProps('batch');
    $exportDetails = ['payment_date' => '2026-10-31', 'batch_version' => $batch['version']];
    $this->post($export, $exportDetails)->assertOk();

    $this->delete(route('payroll.destroy', [$team->id, $prior]), [
        'revision' => $prior->revision,
        'finalised' => true,
    ])->assertRedirect(route('payroll.index', ['payroll_team' => $team, 'month' => $month]));

    $this->assertSoftDeleted($prior);
    $this->assertModelExists($row);
    $this->assertDatabaseHas('payroll_export_events', ['payroll_run_id' => $prior->id]);
    $this->get($payment)->assertNotFound();
    $this->post($export, $exportDetails)->assertNotFound();
    $this->get(route('payroll.payslip', [$team->id, $prior, $row]))->assertNotFound();
    $this->get(route('payroll.index', ['payroll_team' => $team, 'month' => '2026-11']))
        ->assertInertia(fn ($page) => $page->where('run.id', $draft->id)->where('previous', null));
});

it('keeps the payroll when the delete confirmation uses an older revision or status', function (int $revisionOffset, bool $finalised) {
    [$admin, $prior] = seedPayroll();

    $this->actingAs($admin)->delete(route('payroll.destroy', [$admin->currentTeam->id, $prior]), [
        'revision' => $prior->revision + $revisionOffset,
        'finalised' => $finalised,
    ])->assertSessionHasErrors(['run' => 'This payroll changed. Review it before deleting it.']);

    $this->assertNotSoftDeleted($prior);
})->with(['older revision' => [-1, true], 'draft confirmation' => [0, false]]);
