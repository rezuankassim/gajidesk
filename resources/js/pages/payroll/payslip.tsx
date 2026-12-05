import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Printer } from 'lucide-react';
import {
    money,
    monthName,
    rollup,
    usePayrollTeam,
    Workspace,
} from '@/components/payroll/workspace';
import type { Employer, Item, Result } from '@/components/payroll/workspace';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/payroll';

const sections = [
    ['earnings', 'Earnings'],
    ['reimbursements', 'Reimbursements'],
    ['deductions', 'Employee deductions'],
    ['contributions', 'Employer contributions'],
] as const;

function deductionNote(item: Item): string | undefined {
    if (
        item.bucket === 'deductions' &&
        (item.key.startsWith('adjustments:') ||
            item.key.startsWith('recurring:'))
    ) {
        return item.reason?.trim();
    }

    return undefined;
}

export default function Payslip({
    employer,
    employee,
    month,
    result,
}: {
    employer: Employer;
    employee: { name: string; code: string };
    month: string;
    result: Result;
}) {
    const { id: team } = usePayrollTeam();
    return (
        <Workspace employer={employer} section="Payslip">
            <Head title={`Payslip · ${employee.name} · ${monthName(month)}`} />
            <div className="mx-auto grid max-w-4xl gap-4 print:block print:max-w-none">
                <div className="flex flex-wrap items-center justify-between gap-2 print:hidden">
                    <Link
                        className="inline-flex items-center gap-2 text-sm font-medium text-primary hover:underline"
                        href={index(team, { query: { month } })}
                    >
                        <ArrowLeft className="size-4" /> Back to worksheet
                    </Link>
                    <Button onClick={() => window.print()}>
                        <Printer data-icon="inline-start" /> Print payslip
                    </Button>
                </div>
                <article className="payroll-payslip grid gap-6 rounded-xl border bg-card p-4 sm:p-8 print:block print:rounded-none print:border-0 print:p-0">
                    <header className="grid gap-3 border-b border-border pb-5 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] print:break-inside-avoid print:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] print:pb-3">
                        <div>
                            <h1 className="text-3xl font-semibold tracking-tight print:text-2xl">
                                Payslip
                            </h1>
                            <p className="mt-1 text-sm text-muted-foreground">
                                {monthName(month)} · MYR
                            </p>
                        </div>
                        <div className="text-sm wrap-anywhere sm:text-right print:text-right">
                            <p className="font-semibold">{employer.name}</p>
                            <p className="mt-1 text-muted-foreground">
                                {employer.work_location},{' '}
                                {employer.jurisdiction}
                            </p>
                        </div>
                    </header>
                    <div className="grid items-center gap-3 rounded-lg border border-border bg-muted/50 p-4 sm:grid-cols-[minmax(0,1fr)_auto] print:mt-4 print:break-inside-avoid print:grid-cols-[minmax(0,1fr)_auto] print:bg-transparent print:px-3 print:py-2">
                        <div className="wrap-anywhere">
                            <p className="text-sm text-muted-foreground">
                                Employee
                            </p>
                            <p className="text-base font-semibold">
                                {employee.name}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {employee.code}
                            </p>
                        </div>
                        <div className="sm:text-right print:text-right">
                            <p className="text-sm text-muted-foreground">
                                Net pay
                            </p>
                            <p className="text-2xl font-semibold tracking-tight whitespace-nowrap tabular-nums sm:text-3xl print:text-xl">
                                {money(result.net)}
                            </p>
                        </div>
                    </div>
                    {sections.map(([key, label]) => {
                        const items = result.items.filter(
                            (item) => item.bucket === key,
                        );
                        return (
                            items.length > 0 && (
                                <section
                                    key={key}
                                    className="text-sm print:mt-4"
                                >
                                    <h2 className="border-b border-border pb-2 font-semibold print:break-after-avoid-page print:pb-1">
                                        {label}
                                    </h2>
                                    <dl>
                                        {items.map((item, i) => {
                                            const detail =
                                                item.detail ||
                                                deductionNote(item);
                                            return (
                                                <div
                                                    key={i}
                                                    className="grid grid-cols-[minmax(0,1fr)_auto] gap-3 border-b border-border/60 py-2.5 last:border-0 print:break-inside-avoid print:py-1"
                                                >
                                                    <dt className="wrap-anywhere">
                                                        {item.label}
                                                        {detail && (
                                                            <span className="mt-0.5 block text-xs whitespace-pre-line text-muted-foreground">
                                                                {detail}
                                                            </span>
                                                        )}
                                                    </dt>
                                                    <dd className="text-right whitespace-nowrap tabular-nums">
                                                        {money(item.sen)}
                                                    </dd>
                                                </div>
                                            );
                                        })}
                                    </dl>
                                </section>
                            )
                        );
                    })}
                    <footer className="border-t border-border pt-4 print:mt-4 print:break-inside-avoid print:pt-2">
                        <dl className="grid grid-cols-2 gap-x-3 gap-y-3 text-sm sm:grid-cols-4 print:grid-cols-4 print:text-xs">
                            {rollup.map(([label, key]) =>
                                key === 'net' ? null : (
                                    <div
                                        key={key}
                                        className="grid content-start gap-1"
                                    >
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd className="font-semibold whitespace-nowrap tabular-nums">
                                            {money(result[key])}
                                        </dd>
                                    </div>
                                ),
                            )}
                        </dl>
                    </footer>
                </article>
            </div>
        </Workspace>
    );
}
