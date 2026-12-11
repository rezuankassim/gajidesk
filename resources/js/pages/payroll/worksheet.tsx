import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    ArrowDownRight,
    ArrowRight,
    ArrowUpRight,
    CalendarDays,
    CheckCircle2,
    CircleAlert,
    FileText,
    ListFilter,
    LockKeyhole,
    Plus,
    Search,
    Trash2,
    UsersRound,
    Wallet,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Badge } from '@/components/ui/badge';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Label } from '@/components/ui/label';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import {
    decimal,
    Errors,
    Field,
    initials,
    money,
    monthName,
    Panel,
    payBasisOptions,
    PayTotals,
    selectClass,
    usePayrollTeam,
    Workspace,
} from '@/components/payroll/workspace';
import type { Employer, Result } from '@/components/payroll/workspace';
import type { PayBasis } from '@/components/payroll/workspace';
import { WorkTotalsSheet } from '@/components/payroll/work-totals-sheet';
import type { WorkEmployee } from '@/components/payroll/work-totals-sheet';
import {
    adjustments,
    applyDirectoryPay,
    carryForward,
    correctRow,
    destroy,
    directory,
    finalise,
    index,
    payment,
    payslip,
    statutory,
    store,
} from '@/routes/payroll';

type Adjustment = {
    type: string;
    label: string;
    sen: number;
    reason: string | null;
};
type Review = {
    basis: 'verified' | 'not_applicable';
    sen: number;
    reason: string | null;
    stale?: boolean;
    carried_from?: { run_id: number; month: string };
};
type DirectoryPay = { pay_basis: PayBasis; salary_sen: number };
type Row = {
    id: number;
    inputs: {
        name: string;
        code: string;
        partial_month: boolean;
        starts_on: string;
        ends_on: string | null;
        salary_sen: number;
        pay_basis?: PayBasis;
        work_units?: number | null;
        adjustments: Adjustment[];
        statutory: Record<string, Review>;
        proration: { sen: number; reason: string } | null;
    };
    directory_pay: DirectoryPay | null;
    result: Result;
    correction: Pick<Row, 'inputs' | 'result' | 'directory_pay'> | null;
    delta: number | null;
    new_employee: boolean;
    changes: string[];
};
type Run = { id: number; revision: number; finalised_at: string | null };
type Props = {
    employer: Employer | null;
    month: string;
    months: { month: string; finalised: boolean }[] | null;
    run: Run | null;
    rows: Row[];
    previous: { id: number; month: string } | null;
    canFillMissingStatutory: boolean;
    departures: string[];
    totals: {
        headcount: number;
        issues: number;
        unresolved: number;
        estimated: number;
        earnings: number;
        reimbursements: number;
        deductions: number;
        contributions: number;
        net: number;
    };
    statutoryLabels: Record<string, string>;
    optionalStatutoryLabels: Record<string, string>;
    adjustmentLabels: Record<string, string>;
};

export default function Worksheet({
    employer,
    month,
    months,
    run,
    rows,
    previous,
    canFillMissingStatutory,
    departures,
    totals,
    statutoryLabels,
    optionalStatutoryLabels,
    adjustmentLabels,
}: Props) {
    const { id: team } = usePayrollTeam();
    const [search, setSearch] = useState('');
    const [issuesOnly, setIssuesOnly] = useState(false);
    const [selected, setSelected] = useState<number | null>(null);
    const [review, setReview] = useState(false);
    const [workEntry, setWorkEntry] = useState<{
        open: boolean;
        employeeId: number | null;
    }>({ open: false, employeeId: null });
    const [period, setPeriod] = useState(month);
    const createForm = useForm({ month });
    const finalizeForm = useForm({
        revision: run?.revision ?? 0,
        comparison_id: previous?.id ?? null,
    });
    const selectedRow = rows.find((employee) => employee.id === selected);
    const row = selectedRow?.correction
        ? { ...selectedRow, ...selectedRow.correction }
        : selectedRow;
    const finalised = Boolean(run?.finalised_at);
    const canEditRow = !finalised || Boolean(row?.correction);
    const workEmployees = rows.flatMap<WorkEmployee>((employee) => {
        const { id, correction } = employee;
        if (finalised && !correction) return [];
        const inputs = correction?.inputs ?? employee.inputs;
        if (inputs.pay_basis !== 'daily' && inputs.pay_basis !== 'hourly')
            return [];

        return [
            {
                id,
                name: inputs.name,
                code: inputs.code,
                basis: inputs.pay_basis,
                rate: inputs.salary_sen,
                units: inputs.work_units ?? null,
            },
        ];
    });
    const employeesWithCarriedAmounts = rows.filter((employee) =>
        Object.values(employee.inputs.statutory).some(
            (entry) => entry.carried_from,
        ),
    ).length;
    const reviewedAmount = (employee: Row, side: 'employer' | 'employee') =>
        Object.keys(statutoryLabels)
            .filter((key) => key.endsWith('_' + side))
            .every((key) => employee.inputs.statutory[key])
            ? employee.result[
                  side === 'employee' ? 'deductions' : 'contributions'
              ]
            : null;
    const visibleRows = rows.filter(
        (employee) =>
            (!issuesOnly || employee.result.issues.length > 0) &&
            `${employee.inputs.name} ${employee.inputs.code}`
                .toLowerCase()
                .includes(search.trim().toLowerCase()),
    );
    const totalNote = [
        totals.unresolved > 0
            ? `${totals.unresolved} awaiting an amount`
            : null,
        totals.estimated > 0 ? `${totals.estimated} provisional` : null,
    ]
        .filter(Boolean)
        .join(' · ');

    function openMonth(value: string) {
        if (value) router.get(index.url(team), { month: value });
    }

    return (
        <Workspace employer={employer} section="Monthly payroll">
            <Head title="Monthly payroll" />
            <div className="payroll-heading mb-6 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <div className="mb-2 flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <CalendarDays className="size-4" /> {monthName(month)}
                        {run && (
                            <Badge
                                variant={finalised ? 'secondary' : 'outline'}
                            >
                                {finalised ? 'Finalised' : 'Draft'}
                            </Badge>
                        )}
                    </div>
                    <h1 className="text-3xl font-semibold tracking-tight">
                        Monthly payroll
                    </h1>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {previous
                            ? `Compared with finalised payroll for ${monthName(previous.month)}.`
                            : 'Review monthly pay for your employees.'}
                    </p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {run && (
                        <DeletePayrollDialog
                            key={run.id}
                            run={run}
                            month={month}
                        />
                    )}
                    <Dialog>
                        <DialogTrigger asChild>
                            <Button variant="outline">
                                <CalendarDays data-icon="inline-start" /> Choose
                                month
                            </Button>
                        </DialogTrigger>
                        <DialogContent className="payroll-theme">
                            <DialogHeader>
                                <DialogTitle>Open a payroll month</DialogTitle>
                                <DialogDescription>
                                    Select a month to view or start its
                                    worksheet.
                                </DialogDescription>
                            </DialogHeader>
                            <form
                                className="flex items-end gap-2"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    openMonth(period);
                                }}
                            >
                                <div className="flex-1">
                                    <Field label="Payroll month">
                                        <Input
                                            type="month"
                                            required
                                            value={period}
                                            onChange={(event) =>
                                                setPeriod(event.target.value)
                                            }
                                        />
                                    </Field>
                                </div>
                                <Button type="submit">Open month</Button>
                            </form>
                            {(months?.length ?? 0) > 0 && (
                                <ul className="max-h-64 overflow-auto text-sm">
                                    {months?.map((entry) => (
                                        <li key={entry.month}>
                                            <Link
                                                href={index(team, {
                                                    query: {
                                                        month: entry.month,
                                                    },
                                                })}
                                                className="flex justify-between gap-2 rounded-md p-2 hover:bg-muted"
                                            >
                                                {monthName(entry.month)}{' '}
                                                <Badge variant="outline">
                                                    {entry.finalised
                                                        ? 'Finalised'
                                                        : 'Draft'}
                                                </Badge>
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </DialogContent>
                    </Dialog>
                    {run &&
                        (finalised ? (
                            <Button asChild>
                                <Link href={payment([team, run.id])}>
                                    Review payment{' '}
                                    <ArrowRight data-icon="inline-end" />
                                </Link>
                            </Button>
                        ) : (
                            <Dialog open={review} onOpenChange={setReview}>
                                <DialogTrigger asChild>
                                    <Button>
                                        <LockKeyhole data-icon="inline-start" />{' '}
                                        Review &amp; finalise
                                    </Button>
                                </DialogTrigger>
                                <DialogContent className="payroll-theme">
                                    <DialogHeader>
                                        <DialogTitle>
                                            Review {monthName(month)}
                                        </DialogTitle>
                                        <DialogDescription>
                                            {totals.headcount} employees · MYR
                                        </DialogDescription>
                                    </DialogHeader>
                                    <PayTotals totals={totals} />
                                    {employeesWithCarriedAmounts > 0 && (
                                        <p className="text-sm text-muted-foreground">
                                            Finalising confirms the statutory
                                            amounts carried forward for{' '}
                                            {employeesWithCarriedAmounts}{' '}
                                            {employeesWithCarriedAmounts === 1
                                                ? 'employee'
                                                : 'employees'}
                                            .
                                        </p>
                                    )}
                                    {totalNote && (
                                        <p className="text-sm text-muted-foreground">
                                            {totalNote}
                                        </p>
                                    )}
                                    <Errors errors={finalizeForm.errors} />
                                    {totals.issues > 0 && (
                                        <p className="text-sm text-destructive">
                                            Resolve every pay issue before
                                            finalising.
                                        </p>
                                    )}
                                    <Button
                                        disabled={
                                            totals.issues > 0 ||
                                            totals.headcount === 0 ||
                                            finalizeForm.processing
                                        }
                                        onClick={() => {
                                            finalizeForm.transform(() => ({
                                                revision: run.revision,
                                                comparison_id:
                                                    previous?.id ?? null,
                                            }));
                                            finalizeForm.post(
                                                finalise.url([team, run.id]),
                                                {
                                                    preserveScroll: true,
                                                    onSuccess: () =>
                                                        setReview(false),
                                                },
                                            );
                                        }}
                                    >
                                        Finalise payroll
                                    </Button>
                                </DialogContent>
                            </Dialog>
                        ))}
                </div>
            </div>

            {!run || !employer ? (
                <Panel
                    title={
                        employer ? 'Start this month' : 'Set up the employer'
                    }
                >
                    <div className="grid justify-items-start gap-3 p-5">
                        <p className="text-sm text-muted-foreground">
                            {employer
                                ? 'Start with directory pay rates and recurring items. Enter worked totals for daily and hourly employees.'
                                : 'Add the company and employees before you create a worksheet.'}
                        </p>
                        {employer ? (
                            <Button
                                disabled={createForm.processing}
                                onClick={() => {
                                    createForm.transform(() => ({ month }));
                                    createForm.post(store.url(team));
                                }}
                            >
                                <Plus data-icon="inline-start" /> Create
                                worksheet
                            </Button>
                        ) : (
                            <Button asChild>
                                <Link href={directory(team)}>
                                    Open employer setup
                                </Link>
                            </Button>
                        )}
                        <Errors errors={createForm.errors} />
                    </div>
                </Panel>
            ) : (
                <>
                    <div className="mb-6 grid gap-3 sm:grid-cols-3">
                        {[
                            {
                                icon: UsersRound,
                                title: 'Employees',
                                tone: 'bg-muted text-muted-foreground',
                                value: totals.headcount,
                                note: 'Employees in this worksheet',
                            },
                            {
                                icon: Wallet,
                                title: totalNote
                                    ? 'Provisional net pay'
                                    : 'Net payable',
                                tone: 'bg-accent text-accent-foreground',
                                value: money(
                                    totals.unresolved > 0 &&
                                        totals.unresolved === totals.headcount
                                        ? null
                                        : totals.net,
                                ),
                                note:
                                    totalNote || 'MYR · Employee take-home pay',
                            },
                            {
                                icon: totals.issues
                                    ? CircleAlert
                                    : CheckCircle2,
                                title: 'Needs review',
                                tone: totals.issues
                                    ? 'payroll-warning'
                                    : 'payroll-success',
                                value: totals.issues,
                                note: totals.issues
                                    ? 'Open flagged rows to resolve pay'
                                    : finalised
                                      ? 'All employees reviewed'
                                      : 'Ready to finalise',
                            },
                        ].map(({ icon: Icon, title, value, note, tone }) => (
                            <Card className="gap-3 py-4" key={title}>
                                <CardHeader className="px-5">
                                    <CardTitle className="flex items-center gap-2.5 text-sm font-medium">
                                        <span
                                            className={cn(
                                                'grid size-8 place-items-center rounded-md',
                                                tone,
                                            )}
                                        >
                                            <Icon
                                                aria-hidden="true"
                                                className="size-4"
                                            />
                                        </span>
                                        {title}
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="px-5">
                                    <p className="text-3xl leading-tight font-semibold tracking-tight tabular-nums">
                                        {value}
                                    </p>
                                    <CardDescription className="mt-1 text-xs">
                                        {note}
                                    </CardDescription>
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                    <Panel
                        title="Payroll worksheet"
                        action={
                            <div className="flex flex-wrap items-center gap-2">
                                {workEmployees.length > 0 && (
                                    <WorkTotalsSheet
                                        key={run.id}
                                        employees={workEmployees.filter(
                                            (employee) =>
                                                workEntry.employeeId === null ||
                                                workEntry.employeeId ===
                                                    employee.id,
                                        )}
                                        run={run}
                                        month={month}
                                        open={workEntry.open}
                                        showTrigger={!finalised}
                                        onOpenChange={(open) => {
                                            if (finalised && !open) {
                                                setSelected(
                                                    workEntry.employeeId,
                                                );
                                            }
                                            setWorkEntry((entry) =>
                                                open
                                                    ? { open, employeeId: null }
                                                    : { ...entry, open },
                                            );
                                        }}
                                    />
                                )}
                                {!finalised && (
                                    <FillStatutoryDialog
                                        key={run.id}
                                        run={run}
                                        source={
                                            canFillMissingStatutory
                                                ? previous
                                                : null
                                        }
                                    />
                                )}
                                <div className="relative">
                                    <Search className="pointer-events-none absolute top-2.5 left-2.5 size-4 text-muted-foreground" />
                                    <Input
                                        className="w-44 pl-8"
                                        placeholder="Find employee"
                                        aria-label="Find employee"
                                        value={search}
                                        onChange={(event) =>
                                            setSearch(event.target.value)
                                        }
                                    />
                                </div>
                                <Button
                                    variant={
                                        issuesOnly ? 'secondary' : 'outline'
                                    }
                                    aria-pressed={issuesOnly}
                                    onClick={() => setIssuesOnly(!issuesOnly)}
                                >
                                    <ListFilter data-icon="inline-start" />{' '}
                                    Needs review
                                </Button>
                            </div>
                        }
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[950px] text-left text-sm">
                                <thead className="bg-muted/70 text-xs text-muted-foreground">
                                    <tr>
                                        {[
                                            'Employee',
                                            'Basic pay',
                                            'Additions',
                                            'Reimbursements',
                                            'Deductions',
                                            'Net pay',
                                            'Monthly change',
                                            'Review',
                                        ].map((label, i) => (
                                            <th
                                                key={label}
                                                scope="col"
                                                className={`px-3 py-3 font-medium ${i === 0 ? 'pl-5' : i < 6 ? 'text-right' : ''}`}
                                            >
                                                {label}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {visibleRows.map((employee) => (
                                        <tr
                                            key={employee.id}
                                            className="transition-colors hover:bg-muted/40"
                                        >
                                            <td className="px-3 py-3.5 pl-5">
                                                <button
                                                    className="flex items-center gap-3 text-left hover:text-primary hover:underline"
                                                    onClick={() =>
                                                        setSelected(employee.id)
                                                    }
                                                >
                                                    <Avatar className="size-8">
                                                        <AvatarFallback className="bg-muted text-xs font-semibold text-muted-foreground">
                                                            {initials(
                                                                employee.inputs
                                                                    .name,
                                                            )}
                                                        </AvatarFallback>
                                                    </Avatar>
                                                    <span className="min-w-32">
                                                        <span className="block font-semibold">
                                                            {
                                                                employee.inputs
                                                                    .name
                                                            }
                                                        </span>
                                                        <span className="block text-xs text-muted-foreground">
                                                            {
                                                                employee.inputs
                                                                    .code
                                                            }
                                                        </span>
                                                    </span>
                                                </button>
                                            </td>
                                            <td className="px-3 py-3.5 text-right whitespace-nowrap text-muted-foreground tabular-nums">
                                                {money(employee.result.basic)}
                                                {employee.directory_pay ? (
                                                    <Button
                                                        variant="link"
                                                        size="sm"
                                                        className="ml-auto flex px-0"
                                                        onClick={() =>
                                                            setSelected(
                                                                employee.id,
                                                            )
                                                        }
                                                    >
                                                        Review directory pay
                                                    </Button>
                                                ) : (
                                                    !finalised &&
                                                    workUnit(employee) && (
                                                        <Button
                                                            variant="link"
                                                            size="sm"
                                                            className="ml-auto flex px-0"
                                                            onClick={() =>
                                                                setWorkEntry({
                                                                    open: true,
                                                                    employeeId:
                                                                        employee.id,
                                                                })
                                                            }
                                                        >
                                                            {needsWorkTotals(
                                                                employee,
                                                            )
                                                                ? 'Enter'
                                                                : 'Edit'}{' '}
                                                            {workUnit(employee)}
                                                        </Button>
                                                    )
                                                )}
                                            </td>
                                            {[
                                                employee.result.additions,
                                                employee.result.reimbursements,
                                                reviewedAmount(
                                                    employee,
                                                    'employee',
                                                ),
                                                employee.result.net,
                                            ].map((amount, i) => (
                                                <td
                                                    key={i}
                                                    className={`px-3 py-3.5 text-right whitespace-nowrap tabular-nums ${i === 3 ? 'font-semibold' : 'text-muted-foreground'}`}
                                                >
                                                    {money(amount)}
                                                    {i === 3 &&
                                                        employee.result
                                                            .estimated && (
                                                            <span className="block text-[11px] font-normal text-muted-foreground">
                                                                Provisional
                                                            </span>
                                                        )}
                                                    {i === 3 &&
                                                        amount === 0 && (
                                                            <span className="block text-[11px] font-normal text-muted-foreground">
                                                                Excluded from
                                                                payment
                                                            </span>
                                                        )}
                                                </td>
                                            ))}
                                            <td className="px-3 py-3.5 whitespace-nowrap">
                                                <Change row={employee} />
                                            </td>
                                            <td className="px-3 py-3.5 pr-5 whitespace-nowrap">
                                                {employee.result.issues
                                                    .length ? (
                                                    <button
                                                        onClick={() =>
                                                            needsWorkTotals(
                                                                employee,
                                                            )
                                                                ? setWorkEntry({
                                                                      open: true,
                                                                      employeeId:
                                                                          employee.id,
                                                                  })
                                                                : setSelected(
                                                                      employee.id,
                                                                  )
                                                        }
                                                        aria-label={`Review ${employee.inputs.name}`}
                                                    >
                                                        <Badge
                                                            className="payroll-warning"
                                                            variant="outline"
                                                        >
                                                            {needsWorkTotals(
                                                                employee,
                                                            )
                                                                ? employee
                                                                      .inputs
                                                                      .pay_basis ===
                                                                  'daily'
                                                                    ? 'Enter days'
                                                                    : 'Enter hours'
                                                                : 'Needs review'}
                                                        </Badge>
                                                    </button>
                                                ) : finalised ? (
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <Link
                                                            className="inline-flex items-center gap-1.5 text-primary hover:underline"
                                                            href={payslip([
                                                                team,
                                                                run.id,
                                                                employee.id,
                                                            ])}
                                                        >
                                                            <FileText className="size-3.5" />{' '}
                                                            Payslip
                                                        </Link>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                setSelected(
                                                                    employee.id,
                                                                )
                                                            }
                                                        >
                                                            {employee.correction
                                                                ? 'Continue correction'
                                                                : 'Review record'}
                                                        </Button>
                                                    </div>
                                                ) : (
                                                    <Badge
                                                        className="payroll-success"
                                                        variant="outline"
                                                    >
                                                        Ready
                                                    </Badge>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                    {visibleRows.length === 0 && (
                                        <tr>
                                            <td
                                                colSpan={8}
                                                className="p-5 text-center text-muted-foreground"
                                            >
                                                {rows.length === 0
                                                    ? 'No employees were active this month.'
                                                    : 'No employees match your filters.'}
                                            </td>
                                        </tr>
                                    )}
                                </tbody>
                            </table>
                        </div>
                        <div className="border-t px-5 py-3 text-xs text-muted-foreground">
                            Showing {visibleRows.length} of {totals.headcount}{' '}
                            employees
                        </div>
                    </Panel>
                    <div className="mt-6 grid gap-5 lg:grid-cols-2">
                        <Panel
                            title="Payroll totals"
                            action={
                                totalNote ? (
                                    <Badge variant="outline">Provisional</Badge>
                                ) : undefined
                            }
                        >
                            <div className="p-5">
                                <PayTotals totals={totals} />
                            </div>
                        </Panel>
                        <Panel
                            title={
                                finalised ? 'Payment handoff' : 'Review queue'
                            }
                        >
                            <div className="grid gap-3 p-5 text-sm">
                                {finalised ? (
                                    <>
                                        <p className="text-muted-foreground">
                                            Review the recipient list and
                                            download the payment preview.
                                        </p>
                                        <Link
                                            href={payment([team, run.id])}
                                            className="inline-flex items-center gap-2 font-medium text-primary hover:underline"
                                        >
                                            Open payment review{' '}
                                            <ArrowRight className="size-4" />
                                        </Link>
                                    </>
                                ) : (
                                    rows
                                        .filter(
                                            (employee) =>
                                                employee.result.issues.length >
                                                0,
                                        )
                                        .map((employee) => (
                                            <button
                                                key={employee.id}
                                                onClick={() =>
                                                    setSelected(employee.id)
                                                }
                                                className="flex items-center gap-3 rounded-lg border p-3 text-left hover:bg-muted"
                                            >
                                                <CircleAlert className="size-4 shrink-0 text-primary" />
                                                <span className="flex-1">
                                                    <strong className="block font-medium">
                                                        {employee.inputs.name}
                                                    </strong>
                                                    <span className="text-xs text-muted-foreground">
                                                        {
                                                            employee.result
                                                                .issues[0]
                                                        }
                                                    </span>
                                                </span>
                                                <ArrowRight className="size-4 shrink-0 text-muted-foreground" />
                                            </button>
                                        ))
                                )}
                                {!finalised && totals.issues === 0 && (
                                    <p className="text-muted-foreground">
                                        All rows are ready for final review.
                                    </p>
                                )}
                                {departures.length > 0 && (
                                    <p className="text-muted-foreground">
                                        Present last run only ·{' '}
                                        {departures.join(', ')}
                                    </p>
                                )}
                            </div>
                        </Panel>
                    </div>
                </>
            )}

            <Sheet
                open={Boolean(row)}
                onOpenChange={(opened) => {
                    if (!opened) setSelected(null);
                }}
            >
                {row && run && (
                    <SheetContent className="payroll-theme w-full gap-0 overflow-y-auto sm:max-w-xl">
                        <div className="border-b p-5 pr-12">
                            <SheetTitle className="text-xl">
                                {row.inputs.name}
                            </SheetTitle>
                            <SheetDescription>
                                {row.inputs.code} · {monthName(month)}
                                {row.result.estimated
                                    ? ' · Provisional net pay'
                                    : ''}
                            </SheetDescription>
                        </div>
                        <div className="grid gap-5 p-5">
                            {row.correction && (
                                <p className="text-sm text-muted-foreground">
                                    Save changes in each section, then apply the
                                    correction to update this employee’s payslip
                                    and payment preview.
                                </p>
                            )}
                            {finalised && !row.correction && (
                                <CorrectionActions
                                    key={row.id}
                                    row={row}
                                    run={run}
                                />
                            )}
                            {row.directory_pay && (
                                <DirectoryPayEditor
                                    key={row.id}
                                    row={row}
                                    pay={row.directory_pay}
                                    run={run}
                                />
                            )}
                            {canEditRow && workUnit(row) && (
                                <Button
                                    variant="outline"
                                    onClick={() => {
                                        setSelected(null);
                                        setWorkEntry({
                                            open: true,
                                            employeeId: row.id,
                                        });
                                    }}
                                >
                                    {needsWorkTotals(row) ? 'Enter' : 'Edit'}{' '}
                                    {workUnit(row)}
                                </Button>
                            )}
                            <PayTotals
                                totals={{
                                    ...row.result,
                                    earnings:
                                        row.result.basic === null
                                            ? null
                                            : row.result.earnings,
                                    deductions: reviewedAmount(row, 'employee'),
                                    contributions: reviewedAmount(
                                        row,
                                        'employer',
                                    ),
                                }}
                            />
                            <section className="grid gap-2">
                                <h3 className="text-sm font-semibold">
                                    Pay breakdown
                                </h3>
                                <ul className="grid gap-2 text-sm">
                                    {row.result.items.map((item, i) => (
                                        <li
                                            key={i}
                                            className="flex justify-between gap-3"
                                        >
                                            <span>
                                                {item.label}
                                                <PayLineReason
                                                    review={
                                                        row.inputs.statutory[
                                                            item.key
                                                        ]
                                                    }
                                                    reason={
                                                        item.detail ??
                                                        item.reason
                                                    }
                                                />
                                            </span>
                                            <span className="whitespace-nowrap tabular-nums">
                                                {money(
                                                    item.bucket === 'deductions'
                                                        ? -item.sen
                                                        : item.sen,
                                                )}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                            {!row.correction && (
                                <section className="grid gap-2 border-t pt-4 text-sm">
                                    <h3 className="font-semibold">
                                        What changed
                                    </h3>
                                    {row.changes.length ? (
                                        <ul className="grid gap-1 text-muted-foreground">
                                            {row.changes.map((change, i) => (
                                                <li key={i}>{change}</li>
                                            ))}
                                        </ul>
                                    ) : (
                                        <p className="text-muted-foreground">
                                            {row.new_employee
                                                ? 'New to payroll this month.'
                                                : row.delta === 0
                                                  ? 'No pay changes since the previous finalised run.'
                                                  : 'A comparison is unavailable until pay is complete and an earlier run exists.'}
                                        </p>
                                    )}
                                </section>
                            )}
                            {row.result.issues.length > 0 && (
                                <ul className="payroll-warning grid gap-1 rounded-lg border p-3 text-sm">
                                    {row.result.issues.map((issue) => (
                                        <li key={issue}>{issue}</li>
                                    ))}
                                </ul>
                            )}
                            {!canEditRow ? (
                                <Button asChild>
                                    <Link
                                        href={payslip([team, run.id, row.id])}
                                    >
                                        <FileText data-icon="inline-start" />{' '}
                                        Open payslip
                                    </Link>
                                </Button>
                            ) : (
                                <>
                                    <AdjustmentEditor
                                        key={`pay-${row.id}-${row.inputs.pay_basis}-${row.inputs.salary_sen}`}
                                        row={row}
                                        run={run}
                                        labels={adjustmentLabels}
                                    />
                                    {!needsWorkTotals(row) && (
                                        <StatutoryEditor
                                            key={`review-${row.id}`}
                                            row={row}
                                            run={run}
                                            labels={statutoryLabels}
                                            optionalLabels={
                                                optionalStatutoryLabels
                                            }
                                        />
                                    )}
                                    {row.correction && (
                                        <CorrectionActions
                                            key={row.id}
                                            row={row}
                                            run={run}
                                        />
                                    )}
                                </>
                            )}
                        </div>
                    </SheetContent>
                )}
            </Sheet>
        </Workspace>
    );
}

function CorrectionActions({ row, run }: { row: Row; run: Run }) {
    const { id: team } = usePayrollTeam();
    const form = useForm({ revision: run.revision, action: 'start' });

    function submit(action: 'start' | 'apply' | 'discard') {
        form.transform(() => ({ revision: run.revision, action }));
        form.submit(correctRow([team, run.id, row.id]), {
            preserveScroll: true,
        });
    }

    return (
        <div className="grid gap-3">
            <Errors errors={form.errors} />
            <div className="flex flex-wrap gap-2">
                {row.correction ? (
                    <>
                        <Button
                            disabled={
                                form.processing || row.result.issues.length > 0
                            }
                            onClick={() => submit('apply')}
                        >
                            Apply correction
                        </Button>
                        <Button
                            variant="outline"
                            disabled={form.processing}
                            onClick={() => submit('discard')}
                        >
                            Discard correction
                        </Button>
                    </>
                ) : (
                    <Button
                        disabled={form.processing}
                        onClick={() => submit('start')}
                    >
                        Edit record
                    </Button>
                )}
            </div>
        </div>
    );
}

function needsWorkTotals(row: Row) {
    return workUnit(row) !== null && row.inputs.work_units == null;
}

function workUnit(row: Row) {
    switch (row.inputs.pay_basis) {
        case 'daily':
            return 'days';
        case 'hourly':
            return 'hours';
        default:
            return null;
    }
}

function DirectoryPayEditor({
    row,
    pay,
    run,
}: {
    row: Row;
    pay: DirectoryPay;
    run: Run;
}) {
    const { id: team } = usePayrollTeam();
    const form = useForm({ revision: run.revision, ...pay });
    const currentBasis = row.inputs.pay_basis ?? 'monthly';
    const changesUnit =
        currentBasis !== pay.pay_basis && row.inputs.work_units != null;

    return (
        <section className="grid gap-2">
            <h3 className="text-sm font-semibold">Directory pay changed</h3>
            <p className="text-sm text-muted-foreground">
                This worksheet uses {money(row.inputs.salary_sen)}/
                {payBasisOptions[currentBasis].unit}. The directory now uses{' '}
                {money(pay.salary_sen)}/{payBasisOptions[pay.pay_basis].unit}.
                {changesUnit &&
                    ' Applying the new pay basis clears the saved hours or days.'}
            </p>
            <Errors errors={form.errors} />
            <Button
                className="justify-self-start"
                disabled={form.processing}
                onClick={() => {
                    form.transform(() => ({ revision: run.revision, ...pay }));
                    form.patch(applyDirectoryPay.url([team, run.id, row.id]), {
                        preserveScroll: true,
                    });
                }}
            >
                {form.processing && <Spinner data-icon="inline-start" />}
                Apply directory pay
            </Button>
        </section>
    );
}

function PayLineReason({
    review,
    reason,
}: {
    review?: Review;
    reason: string | null;
}) {
    const detail = review?.carried_from
        ? [
              `Carried from ${monthName(review.carried_from.month)}`,
              review.basis === 'not_applicable' ? 'Not applicable' : null,
              review.reason,
          ]
              .filter(Boolean)
              .join(' · ')
        : reason;

    return (
        detail && (
            <span className="block text-xs text-muted-foreground">
                {detail}
            </span>
        )
    );
}

function FillStatutoryDialog({
    run,
    source,
}: {
    run: Run;
    source: Props['previous'];
}) {
    const { id: team } = usePayrollTeam();
    const [sourceMonth, setSourceMonth] = useState<string | null>(null);
    const form = useForm({
        revision: run.revision,
        source_id: source?.id ?? 0,
    });

    return (
        <Dialog
            open={sourceMonth !== null}
            onOpenChange={(nextOpen) => {
                if (form.processing) return;

                form.clearErrors();
                if (nextOpen && source) {
                    form.setData({
                        revision: run.revision,
                        source_id: source.id,
                    });
                    setSourceMonth(source.month);
                } else {
                    setSourceMonth(null);
                }
            }}
        >
            {source && (
                <DialogTrigger asChild>
                    <Button variant="outline">
                        Fill missing statutory amounts
                    </Button>
                </DialogTrigger>
            )}
            <DialogContent className="payroll-theme sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Fill missing statutory amounts</DialogTitle>
                    <DialogDescription>
                        Use amounts from {sourceMonth && monthName(sourceMonth)}{' '}
                        to fill blank entries. Saved entries will be kept.
                    </DialogDescription>
                </DialogHeader>
                <Errors errors={form.errors} />
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline" disabled={form.processing}>
                            Cancel
                        </Button>
                    </DialogClose>
                    <Button
                        disabled={
                            form.processing ||
                            form.data.revision !== run.revision ||
                            form.data.source_id !== source?.id
                        }
                        onClick={() => {
                            form.post(carryForward.url([team, run.id]), {
                                preserveScroll: true,
                                onSuccess: () => setSourceMonth(null),
                            });
                        }}
                    >
                        {form.processing && (
                            <Spinner data-icon="inline-start" />
                        )}
                        Fill missing amounts
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function DeletePayrollDialog({ run, month }: { run: Run; month: string }) {
    const { id: team } = usePayrollTeam();
    const [open, setOpen] = useState(false);
    const form = useForm({
        revision: run.revision,
        finalised: Boolean(run.finalised_at),
    });

    return (
        <Dialog
            open={open}
            onOpenChange={(nextOpen) => {
                if (!form.processing) {
                    setOpen(nextOpen);
                    form.clearErrors();
                }
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline">
                    <Trash2 data-icon="inline-start" /> Delete payroll
                </Button>
            </DialogTrigger>
            <DialogContent
                role="alertdialog"
                className="payroll-theme sm:max-w-md"
                onInteractOutside={(event) => event.preventDefault()}
            >
                <DialogHeader>
                    <DialogTitle>
                        Delete {monthName(month)} payroll?
                    </DialogTitle>
                    <DialogDescription>
                        {run.finalised_at
                            ? 'This removes the finalised run, its payslips, and payment batch from the workspace. Any payments already sent still stand.'
                            : 'This removes the draft and its saved payroll adjustments from the workspace.'}
                    </DialogDescription>
                </DialogHeader>
                <Errors errors={form.errors} />
                <DialogFooter>
                    <DialogClose asChild>
                        <Button variant="outline" disabled={form.processing}>
                            Cancel
                        </Button>
                    </DialogClose>
                    <Button
                        variant="destructive"
                        disabled={form.processing}
                        onClick={() => {
                            form.transform(() => ({
                                revision: run.revision,
                                finalised: Boolean(run.finalised_at),
                            }));
                            form.delete(destroy.url([team, run.id]), {
                                onSuccess: () => setOpen(false),
                            });
                        }}
                    >
                        {form.processing && (
                            <Spinner data-icon="inline-start" />
                        )}
                        {form.processing ? 'Deleting…' : 'Delete payroll'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function Change({ row }: { row: Row }) {
    if (row.new_employee)
        return <Badge variant="secondary">New to payroll</Badge>;
    if (row.delta === null)
        return <span className="text-muted-foreground">—</span>;
    if (row.delta === 0)
        return <span className="text-muted-foreground">Unchanged</span>;
    return (
        <span
            className={cn(
                'inline-flex w-fit items-center gap-0.5 rounded-md px-1.5 py-0.5 text-xs font-semibold tabular-nums',
                row.delta > 0 ? 'payroll-success' : 'text-destructive',
            )}
        >
            {row.delta > 0 ? (
                <ArrowUpRight className="size-3.5" />
            ) : (
                <ArrowDownRight className="size-3.5" />
            )}
            {row.delta > 0 && '+'}
            {money(row.delta)}
        </span>
    );
}

function AdjustmentEditor({
    row,
    run,
    labels,
}: {
    row: Row;
    run: Run;
    labels: Record<string, string>;
}) {
    const { id: team } = usePayrollTeam();
    const form = useForm({
        revision: run.revision,
        adjustments: row.inputs.adjustments.map((item) => ({
            type: item.type,
            label: item.label,
            amount: decimal(item.sen),
            reason: item.reason ?? '',
        })),
        proration_amount: row.inputs.proration
            ? decimal(row.inputs.proration.sen)
            : '',
        proration_reason: row.inputs.proration?.reason ?? '',
    });
    const [saved, setSaved] = useState(false);
    return (
        <form
            className="grid gap-3 border-t pt-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.transform((data) => ({ ...data, revision: run.revision }));
                form.patch(adjustments.url([team, run.id, row.id]), {
                    preserveScroll: true,
                    onSuccess: () => setSaved(true),
                });
            }}
        >
            <h3 className="text-sm font-semibold">Monthly adjustments</h3>
            {(row.inputs.pay_basis ?? 'monthly') === 'monthly' &&
                row.inputs.partial_month && (
                    <div className="grid gap-3 rounded-lg border p-3">
                        <div className="text-sm">
                            <strong>Partial month</strong>
                            <p className="text-xs text-muted-foreground">
                                Employment: {row.inputs.starts_on}
                                {row.inputs.ends_on
                                    ? ` to ${row.inputs.ends_on}`
                                    : ''}{' '}
                                · Monthly basic {money(row.inputs.salary_sen)}
                            </p>
                        </div>
                        <Field label="Verified prorated basic pay (RM)">
                            <Input
                                inputMode="decimal"
                                value={form.data.proration_amount}
                                onChange={(event) =>
                                    form.setData(
                                        'proration_amount',
                                        event.target.value,
                                    )
                                }
                            />
                        </Field>
                        <Field label="Proration explanation">
                            <Input
                                value={form.data.proration_reason}
                                onChange={(event) =>
                                    form.setData(
                                        'proration_reason',
                                        event.target.value,
                                    )
                                }
                            />
                        </Field>
                    </div>
                )}
            {form.data.adjustments.map((item, i) => {
                const change = (key: keyof typeof item, value: string) =>
                    form.setData(
                        'adjustments',
                        form.data.adjustments.map((other, index) =>
                            index === i ? { ...other, [key]: value } : other,
                        ),
                    );
                return (
                    <div className="grid gap-2 rounded-lg border p-3" key={i}>
                        <div className="grid grid-cols-[1fr_1fr_auto] items-end gap-2">
                            <Field label="Type">
                                <select
                                    className={selectClass}
                                    value={item.type}
                                    onChange={(event) =>
                                        change('type', event.target.value)
                                    }
                                >
                                    {Object.entries(labels).map(
                                        ([key, label]) => (
                                            <option key={key} value={key}>
                                                {label}
                                            </option>
                                        ),
                                    )}
                                </select>
                            </Field>
                            <Field label="Amount (RM)">
                                <Input
                                    required
                                    inputMode="decimal"
                                    value={item.amount}
                                    onChange={(event) =>
                                        change('amount', event.target.value)
                                    }
                                />
                            </Field>
                            <Button
                                type="button"
                                aria-label={`Remove adjustment ${i + 1}`}
                                variant="ghost"
                                size="icon"
                                onClick={() =>
                                    form.setData(
                                        'adjustments',
                                        form.data.adjustments.filter(
                                            (_, index) => index !== i,
                                        ),
                                    )
                                }
                            >
                                <X className="size-4" />
                            </Button>
                        </div>
                        {(item.type === 'addition' ||
                            item.type === 'deduction' ||
                            item.label) && (
                            <Field label="Adjustment name">
                                <Input
                                    required
                                    value={item.label}
                                    onChange={(event) =>
                                        change('label', event.target.value)
                                    }
                                />
                            </Field>
                        )}
                        <Field
                            label={
                                item.type === 'overtime' ||
                                item.type === 'unpaid_leave'
                                    ? 'Verification reason'
                                    : 'Note (optional)'
                            }
                        >
                            <Input
                                required={
                                    item.type === 'overtime' ||
                                    item.type === 'unpaid_leave'
                                }
                                value={item.reason}
                                onChange={(event) =>
                                    change('reason', event.target.value)
                                }
                            />
                        </Field>
                    </div>
                );
            })}
            <Errors errors={form.errors} />
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    onClick={() =>
                        form.setData('adjustments', [
                            ...form.data.adjustments,
                            {
                                type: 'bonus',
                                label: '',
                                amount: '',
                                reason: '',
                            },
                        ])
                    }
                >
                    <Plus data-icon="inline-start" /> Add adjustment
                </Button>
                <Button type="submit" disabled={form.processing}>
                    Save pay changes
                </Button>
                {saved && (
                    <span
                        role="status"
                        className="text-xs text-muted-foreground"
                    >
                        Worksheet updated
                    </span>
                )}
            </div>
        </form>
    );
}

type StatutoryEditorProps = {
    row: Row;
    run: Run;
    labels: Record<string, string>;
    optionalLabels: Record<string, string>;
};

function StatutoryEditor(props: StatutoryEditorProps) {
    const { row, labels } = props;
    const needsStatutoryReview =
        Object.keys(labels).some((key) => !row.inputs.statutory[key]) ||
        Object.entries(row.inputs.statutory).some(
            ([key, entry]) =>
                entry.stale && (key in labels || entry.basis === 'verified'),
        );

    return (
        <Collapsible
            className="grid gap-3 border-t pt-4"
            defaultOpen={needsStatutoryReview}
        >
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h3 className="text-sm font-semibold">
                    Statutory verification
                </h3>
                <CollapsibleTrigger asChild>
                    <Button variant="outline" size="sm">
                        Edit statutory amounts
                    </Button>
                </CollapsibleTrigger>
            </div>
            <CollapsibleContent
                forceMount
                className="data-[state=closed]:hidden"
            >
                <StatutoryForm {...props} />
            </CollapsibleContent>
        </Collapsible>
    );
}

function StatutoryForm({
    row,
    run,
    labels,
    optionalLabels,
}: StatutoryEditorProps) {
    const { id: team } = usePayrollTeam();
    const components = { ...labels, ...optionalLabels };
    const form = useForm({
        revision: run.revision,
        statutory: Object.fromEntries(
            Object.keys(components).map((key) => {
                const existing = row.inputs.statutory[key];
                return [
                    key,
                    {
                        basis: String(
                            existing?.basis ??
                                (key in optionalLabels ? 'not_applicable' : ''),
                        ),
                        amount:
                            existing?.basis === 'verified'
                                ? decimal(existing.sen)
                                : '',
                        reason: existing?.reason ?? '',
                    },
                ];
            }),
        ),
    });
    const [saved, setSaved] = useState(false);

    return (
        <form
            className="grid gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                const element = event.currentTarget;
                form.transform((data) => ({
                    revision: run.revision,
                    statutory: Object.fromEntries(
                        Object.entries(data.statutory).filter(
                            ([key, entry]) =>
                                !(key in optionalLabels) ||
                                entry.basis !== 'not_applicable' ||
                                row.inputs.statutory[key],
                        ),
                    ),
                }));
                form.patch(statutory.url([team, run.id, row.id]), {
                    preserveScroll: true,
                    onSuccess: () => setSaved(true),
                    onError: () =>
                        requestAnimationFrame(() =>
                            element
                                .querySelector<HTMLElement>(
                                    '[aria-invalid="true"]',
                                )
                                ?.focus(),
                        ),
                });
            }}
        >
            <p className="text-sm text-muted-foreground">
                Verify any flagged amounts and update deductions or
                contributions that changed this month.
            </p>
            {Object.entries(components).map(([key, label]) => {
                const entry = form.data.statutory[key];
                const optional = key in optionalLabels;
                const enabled = !optional || entry.basis !== 'not_applicable';
                const verified = entry.basis === 'verified';
                const id = `statutory-${key}`;
                const basisError = form.errors[`statutory.${key}.basis`];
                const amountError = form.errors[`statutory.${key}.amount`];
                const reasonError = form.errors[`statutory.${key}.reason`];
                const carriedFrom = row.inputs.statutory[key]?.carried_from;
                const change = (patch: Partial<typeof entry>) => {
                    setSaved(false);
                    form.clearErrors(
                        `statutory.${key}.basis`,
                        `statutory.${key}.amount`,
                        `statutory.${key}.reason`,
                    );
                    form.setData('statutory', {
                        ...form.data.statutory,
                        [key]: { ...entry, ...patch },
                    });
                };
                return (
                    <fieldset
                        key={key}
                        className="min-w-0 rounded-lg border px-3"
                    >
                        <legend className="px-1 text-sm font-semibold">
                            <span className="inline-flex flex-wrap items-center gap-2">
                                {optional ? (
                                    <>
                                        <Checkbox
                                            id={id}
                                            checked={enabled}
                                            onCheckedChange={(checked) =>
                                                change({
                                                    basis:
                                                        checked === true
                                                            ? ''
                                                            : 'not_applicable',
                                                    amount: '',
                                                    reason: '',
                                                })
                                            }
                                        />
                                        <Label
                                            htmlFor={id}
                                            className="flex min-h-11 cursor-pointer items-center"
                                        >
                                            {label}
                                        </Label>
                                        {!enabled && (
                                            <Badge variant="outline">
                                                Not applicable
                                            </Badge>
                                        )}
                                    </>
                                ) : (
                                    label
                                )}
                                {enabled &&
                                    row.inputs.statutory[key]?.stale && (
                                        <Badge variant="outline">Recheck</Badge>
                                    )}
                                {!enabled && carriedFrom && (
                                    <span className="text-xs font-normal text-muted-foreground">
                                        Carried from{' '}
                                        {monthName(carriedFrom.month)}
                                    </span>
                                )}
                            </span>
                        </legend>
                        {enabled && (
                            <div className="grid gap-3 py-3">
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Field
                                        id={`${id}-basis`}
                                        label="Basis"
                                        requirement="required"
                                        error={basisError}
                                    >
                                        <select
                                            id={`${id}-basis`}
                                            className={selectClass}
                                            required
                                            aria-invalid={
                                                Boolean(basisError) || undefined
                                            }
                                            aria-describedby={
                                                basisError
                                                    ? `${id}-basis-error`
                                                    : undefined
                                            }
                                            value={entry.basis}
                                            onChange={(event) =>
                                                change({
                                                    basis: event.target.value,
                                                    amount:
                                                        event.target.value ===
                                                        'verified'
                                                            ? entry.amount
                                                            : '',
                                                })
                                            }
                                        >
                                            <option value="" disabled>
                                                Select a basis
                                            </option>
                                            <option value="verified">
                                                Manually verified
                                            </option>
                                            {!optional && (
                                                <option value="not_applicable">
                                                    Not applicable
                                                </option>
                                            )}
                                        </select>
                                    </Field>
                                    {(verified || optional) && (
                                        <Field
                                            id={`${id}-amount`}
                                            label="Amount (RM)"
                                            requirement="required"
                                            error={amountError}
                                        >
                                            <Input
                                                id={`${id}-amount`}
                                                required
                                                inputMode="decimal"
                                                aria-invalid={
                                                    Boolean(amountError) ||
                                                    undefined
                                                }
                                                aria-describedby={
                                                    amountError
                                                        ? `${id}-amount-error`
                                                        : undefined
                                                }
                                                value={entry.amount}
                                                onChange={(event) =>
                                                    change({
                                                        amount: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                        </Field>
                                    )}
                                </div>
                                {(entry.basis || optional) && (
                                    <Field
                                        id={`${id}-reason`}
                                        label="Source or reason"
                                        requirement="optional"
                                        error={reasonError}
                                    >
                                        <Input
                                            id={`${id}-reason`}
                                            aria-invalid={
                                                Boolean(reasonError) ||
                                                undefined
                                            }
                                            aria-describedby={
                                                reasonError
                                                    ? `${id}-reason-error`
                                                    : undefined
                                            }
                                            value={entry.reason}
                                            onChange={(event) =>
                                                change({
                                                    reason: event.target.value,
                                                })
                                            }
                                        />
                                    </Field>
                                )}
                            </div>
                        )}
                    </fieldset>
                );
            })}
            <Errors
                errors={Object.fromEntries(
                    Object.entries(form.errors).filter(
                        ([field]) => !field.startsWith('statutory.'),
                    ),
                )}
            />
            <div className="flex flex-wrap items-center gap-2">
                <Button type="submit" disabled={form.processing}>
                    Confirm statutory review
                </Button>
                {saved && (
                    <span
                        role="status"
                        className="text-xs text-muted-foreground"
                    >
                        Review saved
                    </span>
                )}
            </div>
        </form>
    );
}
