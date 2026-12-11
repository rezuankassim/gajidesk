import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { workTotals } from '@/routes/payroll';
import { Errors, Field, money, monthName, usePayrollTeam } from './workspace';

export type WorkEmployee = {
    id: number;
    name: string;
    code: string;
    basis: 'daily' | 'hourly';
    rate: number;
    units: number | null;
};

type Entry = { row_id: number; days: string; hours: string; minutes: string };

function savedEntry({ id, basis, units }: WorkEmployee): Entry {
    return {
        row_id: id,
        days: basis === 'daily' && units !== null ? String(units / 100) : '',
        hours:
            basis === 'hourly' && units !== null
                ? String(Math.floor(units / 60))
                : '',
        minutes:
            basis === 'hourly' && units !== null
                ? String(units % 60).padStart(2, '0')
                : '',
    };
}

function previewBasic(employee: WorkEmployee, entry: Entry): number | null {
    if (employee.basis === 'daily') {
        if (!/^\d{1,7}(\.\d{1,2})?$/.test(entry.days)) return null;

        const [whole, fraction = ''] = entry.days.split('.');
        const hundredths =
            BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0'));
        return Number((BigInt(employee.rate) * hundredths + 50n) / 100n);
    }

    if (
        (!entry.hours && !entry.minutes) ||
        !/^\d{0,3}$/.test(entry.hours) ||
        !/^([0-5]?\d)?$/.test(entry.minutes)
    ) {
        return null;
    }

    const minutes = Number(entry.hours) * 60 + Number(entry.minutes);
    return minutes <= 31 * 24 * 60
        ? Math.floor((employee.rate * minutes + 30) / 60)
        : null;
}

export function WorkTotalsSheet({
    employees,
    run,
    month,
    open,
    onOpenChange,
    showTrigger = true,
}: {
    employees: WorkEmployee[];
    run: { id: number; revision: number };
    month: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    showTrigger?: boolean;
}) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            {showTrigger && (
                <SheetTrigger asChild>
                    <Button variant="outline" className="min-h-11">
                        Enter days and hours
                    </Button>
                </SheetTrigger>
            )}
            <SheetContent className="payroll-theme w-full gap-0 sm:max-w-2xl">
                <SheetHeader className="border-b px-5 pr-12">
                    <SheetTitle>
                        Days and hours for {monthName(month)}
                    </SheetTitle>
                    <SheetDescription>
                        Enter totals at each employee’s basic rate. Enter zero
                        if they did no work this month.
                    </SheetDescription>
                </SheetHeader>
                <WorkTotalsForm
                    employees={employees}
                    run={run}
                    close={() => onOpenChange(false)}
                />
            </SheetContent>
        </Sheet>
    );
}

function WorkTotalsForm({
    employees,
    run,
    close,
}: {
    employees: WorkEmployee[];
    run: { id: number; revision: number };
    close: () => void;
}) {
    const { id: team } = usePayrollTeam();
    const saved = employees.map(savedEntry);
    const form = useForm({ revision: run.revision, rows: saved });
    const errors: Partial<Record<string, string>> = form.errors;
    const stale = form.data.revision !== run.revision;
    const [submittedIds, setSubmittedIds] = useState<number[]>([]);
    const changed = form.data.rows.filter(
        (entry, index) =>
            entry.days !== saved[index].days ||
            entry.hours !== saved[index].hours ||
            entry.minutes !== saved[index].minutes,
    );

    return (
        <form
            className="flex min-h-0 flex-1 flex-col"
            onSubmit={(event) => {
                event.preventDefault();
                const element = event.currentTarget;
                setSubmittedIds(changed.map(({ row_id }) => row_id));
                form.transform(({ revision }) => ({ revision, rows: changed }));
                form.patch(workTotals.url([team, run.id]), {
                    preserveScroll: true,
                    onSuccess: close,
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
            <div className="grid flex-1 content-start gap-5 overflow-y-auto p-5">
                <Errors
                    errors={{
                        run: errors.run,
                        rows: errors.rows,
                        revision: stale
                            ? 'Close and reopen this panel to use the latest worksheet.'
                            : undefined,
                    }}
                />
                {(
                    [
                        {
                            basis: 'daily',
                            title: 'Daily employees',
                            fields: [{ key: 'days', label: 'Days' }],
                        },
                        {
                            basis: 'hourly',
                            title: 'Hourly employees',
                            fields: [
                                { key: 'hours', label: 'Hours' },
                                { key: 'minutes', label: 'Minutes' },
                            ],
                        },
                    ] as const
                ).map(({ basis, title, fields }) => {
                    if (!employees.some((employee) => employee.basis === basis))
                        return null;

                    return (
                        <section
                            key={basis}
                            aria-labelledby={`work-${basis}-heading`}
                        >
                            <h3
                                id={`work-${basis}-heading`}
                                className="pb-2 text-sm font-semibold"
                            >
                                {title}
                            </h3>
                            <ul className="divide-y rounded-lg border">
                                {employees.map((employee, index) => {
                                    if (employee.basis !== basis) return null;

                                    const entry = form.data.rows[index];
                                    const submittedIndex = submittedIds.indexOf(
                                        employee.id,
                                    );
                                    const rowError =
                                        errors[`rows.${submittedIndex}.row_id`];

                                    return (
                                        <li
                                            key={employee.id}
                                            className="grid gap-3 p-3 sm:grid-cols-[minmax(0,1fr)_11rem_6rem]"
                                        >
                                            <div className="min-w-0">
                                                <p className="text-sm font-medium break-words">
                                                    {employee.name}
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    {employee.code} ·{' '}
                                                    {money(employee.rate)}/
                                                    {basis === 'daily'
                                                        ? 'day'
                                                        : 'hour'}
                                                </p>
                                                {rowError && (
                                                    <p
                                                        className="text-sm text-destructive"
                                                        role="alert"
                                                    >
                                                        {rowError}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="flex items-start gap-2">
                                                {fields.map(
                                                    ({ key, label }) => {
                                                        const id = `work-${employee.id}-${key}`;
                                                        const errorKey =
                                                            `rows.${submittedIndex}.${key}` as const;
                                                        const error =
                                                            errors[errorKey];
                                                        return (
                                                            <div
                                                                className="min-w-0 flex-1"
                                                                key={key}
                                                            >
                                                                <Field
                                                                    id={id}
                                                                    label={
                                                                        label
                                                                    }
                                                                    error={
                                                                        error
                                                                    }
                                                                >
                                                                    <Input
                                                                        id={id}
                                                                        className="min-h-11"
                                                                        disabled={
                                                                            form.processing
                                                                        }
                                                                        inputMode={
                                                                            key ===
                                                                            'days'
                                                                                ? 'decimal'
                                                                                : 'numeric'
                                                                        }
                                                                        aria-label={`${employee.name} ${label.toLowerCase()}`}
                                                                        aria-invalid={
                                                                            Boolean(
                                                                                error,
                                                                            ) ||
                                                                            undefined
                                                                        }
                                                                        aria-describedby={
                                                                            error
                                                                                ? `${id}-error`
                                                                                : undefined
                                                                        }
                                                                        value={
                                                                            entry[
                                                                                key
                                                                            ]
                                                                        }
                                                                        onChange={(
                                                                            event,
                                                                        ) => {
                                                                            form.setData(
                                                                                `rows.${index}.${key}`,
                                                                                event
                                                                                    .target
                                                                                    .value,
                                                                            );
                                                                            form.clearErrors(
                                                                                errorKey,
                                                                            );
                                                                        }}
                                                                    />
                                                                </Field>
                                                            </div>
                                                        );
                                                    },
                                                )}
                                            </div>
                                            <div className="text-sm sm:text-right">
                                                <p className="text-xs text-muted-foreground">
                                                    Basic pay
                                                </p>
                                                <output
                                                    className="font-medium tabular-nums"
                                                    aria-label={`${employee.name} basic pay preview`}
                                                >
                                                    {money(
                                                        previewBasic(
                                                            employee,
                                                            entry,
                                                        ),
                                                    )}
                                                </output>
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        </section>
                    );
                })}
            </div>
            <SheetFooter className="border-t sm:flex-row sm:justify-end">
                <SheetClose asChild>
                    <Button
                        type="button"
                        variant="outline"
                        className="min-h-11"
                        disabled={form.processing}
                    >
                        Cancel
                    </Button>
                </SheetClose>
                <Button
                    type="submit"
                    className="min-h-11"
                    disabled={form.processing || stale || changed.length === 0}
                >
                    {form.processing && <Spinner data-icon="inline-start" />}
                    Save worked totals
                </Button>
            </SheetFooter>
        </form>
    );
}
