import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, CircleAlert, Download, Landmark } from 'lucide-react';
import { useState } from 'react';
import {
    BeneficiaryFields,
    emptyBeneficiary,
} from '@/components/payroll/beneficiary-fields';
import {
    Errors,
    Field,
    money,
    monthName,
    Panel,
    usePayrollTeam,
    Workspace,
} from '@/components/payroll/workspace';
import type { Employer } from '@/components/payroll/workspace';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { correct, download, index, payment } from '@/routes/payroll';

type PaymentEmployee = {
    row_id: number;
    name: string;
    code: string;
    net: number;
};
type Recipient = PaymentEmployee & {
    bank: string | null;
    account: string | null;
    revision: number | null;
};
type Batch = {
    recipients: Recipient[];
    outsideTransfers: PaymentEmployee[];
    excluded: string[];
    total: number;
    outsideTransferTotal: number;
    version: string;
    limitExceeded: boolean;
};

export default function Payment({
    employer,
    run,
    month,
    paymentDate,
    batch,
    csrf,
}: {
    employer: Employer;
    run: number;
    month: string;
    paymentDate: string;
    batch: Batch;
    csrf: string;
}) {
    const [date, setDate] = useState(paymentDate);
    const [recipient, setRecipient] = useState<
        (PaymentEmployee & { account?: string | null }) | null
    >(null);
    const { id: team } = usePayrollTeam();
    const { errors } = usePage().props;

    return (
        <Workspace employer={employer} section="Payment review">
            <Head title="Payment review" />
            <Link
                className="mb-3 inline-flex items-center gap-2 text-sm font-medium text-primary hover:underline"
                href={index(team, { query: { month } })}
            >
                <ArrowLeft className="size-4" /> Back to worksheet
            </Link>
            <div className="mb-6">
                <h1 className="text-3xl font-semibold tracking-tight">
                    Payment review
                </h1>
                <p className="mt-1 text-sm text-muted-foreground">
                    {monthName(month)} · Finalised payroll
                </p>
            </div>
            <div className="grid gap-5">
                <Alert>
                    <Landmark />
                    <AlertTitle>Maybank upload file unavailable</AlertTitle>
                    <AlertDescription>
                        The preview is for reconciliation. To enable bank
                        upload, provide the blank template from Maybank2u Biz
                        Maker access under Bulk Payment → Bulk Payment by
                        Entries &amp; File Upload → File Upload/Download.
                    </AlertDescription>
                </Alert>
                {batch.limitExceeded && (
                    <Alert variant="destructive">
                        <CircleAlert />
                        <AlertTitle>
                            Over the published Maybank file-upload limits
                        </AlertTitle>
                        <AlertDescription>
                            The bank lists up to 100 recipients and RM250,000
                            per file. The preview includes all bank recipients.
                        </AlertDescription>
                    </Alert>
                )}
                <Errors errors={errors} />
                <Panel
                    title="Salary payment batch"
                    action={
                        <form
                            className="flex items-end gap-2"
                            onSubmit={(event) => {
                                event.preventDefault();
                                router.get(
                                    payment.url([team, run]),
                                    { payment_date: date },
                                    { preserveScroll: true },
                                );
                            }}
                        >
                            <Field label="Payment date">
                                <Input
                                    required
                                    type="date"
                                    value={date}
                                    onChange={(event) =>
                                        setDate(event.target.value)
                                    }
                                />
                            </Field>
                            <Button
                                type="submit"
                                variant="outline"
                                disabled={date === paymentDate}
                            >
                                Review date
                            </Button>
                        </form>
                    }
                >
                    <dl className="grid gap-4 border-b p-5 sm:grid-cols-3">
                        <div>
                            <dt className="text-sm text-muted-foreground">
                                Transfer total
                            </dt>
                            <dd className="text-2xl font-semibold tabular-nums">
                                {money(batch.total)}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-sm text-muted-foreground">
                                Bank recipients
                            </dt>
                            <dd className="text-2xl font-semibold">
                                {batch.recipients.length}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-sm text-muted-foreground">
                                Excluded for zero pay
                            </dt>
                            <dd className="text-2xl font-semibold">
                                {batch.excluded.length}
                            </dd>
                        </div>
                    </dl>
                    {batch.recipients.length > 0 && (
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[680px] text-left text-sm">
                                <thead className="bg-muted/65 text-xs text-muted-foreground">
                                    <tr>
                                        {[
                                            'Employee',
                                            'Beneficiary bank',
                                            'Account',
                                            'Amount',
                                            'Review',
                                        ].map((label) => (
                                            <th
                                                key={label}
                                                scope="col"
                                                className="px-5 py-3 font-medium"
                                            >
                                                {label}
                                            </th>
                                        ))}
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {batch.recipients.map((row) => (
                                        <tr key={row.row_id}>
                                            <td className="px-5 py-3">
                                                <strong className="font-medium">
                                                    {row.name}
                                                </strong>
                                                <div className="text-xs text-muted-foreground">
                                                    {row.code}
                                                </div>
                                            </td>
                                            <td className="px-5 py-3">
                                                {row.bank ?? '—'}
                                            </td>
                                            <td className="px-5 py-3 tabular-nums">
                                                {row.account ?? '—'}
                                            </td>
                                            <td className="px-5 py-3 font-semibold whitespace-nowrap tabular-nums">
                                                {money(row.net)}
                                            </td>
                                            <td className="px-5 py-3">
                                                {row.revision && (
                                                    <p className="text-xs text-muted-foreground">
                                                        Correction recorded
                                                    </p>
                                                )}
                                                <button
                                                    type="button"
                                                    aria-label={`Correct beneficiary for ${row.name}`}
                                                    className="text-left text-sm font-medium text-primary hover:underline"
                                                    onClick={() =>
                                                        setRecipient(row)
                                                    }
                                                >
                                                    Correct beneficiary
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    {batch.excluded.length > 0 && (
                        <p className="border-t px-5 py-3 text-sm text-muted-foreground">
                            Zero pay · {batch.excluded.join(', ')}
                        </p>
                    )}
                    <div className="grid gap-2 border-t p-5">
                        {batch.recipients.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                No bank transfers to download.
                            </p>
                        )}
                        <form
                            {...download.form([team, run])}
                            className="flex flex-wrap gap-2"
                        >
                            <input type="hidden" name="_token" value={csrf} />
                            <input
                                type="hidden"
                                name="payment_date"
                                value={paymentDate}
                            />
                            <input
                                type="hidden"
                                name="batch_version"
                                value={batch.version}
                            />
                            <Button
                                disabled={
                                    batch.recipients.length === 0 ||
                                    date !== paymentDate
                                }
                                type="submit"
                            >
                                <Download data-icon="inline-start" /> Download
                                Payment preview CSV
                            </Button>
                            <Button disabled type="button" variant="outline">
                                Maybank upload file
                            </Button>
                        </form>
                    </div>
                </Panel>
                {batch.outsideTransfers.length > 0 && (
                    <Panel title="Pay outside bank transfer">
                        <div className="flex flex-wrap items-baseline justify-between gap-2 border-b px-5 py-4">
                            <p className="text-sm text-muted-foreground">
                                These employees have incomplete bank details.
                                Arrange their payment separately.
                            </p>
                            <p className="font-semibold tabular-nums">
                                {money(batch.outsideTransferTotal)}
                            </p>
                        </div>
                        <ul className="divide-y">
                            {batch.outsideTransfers.map((row) => (
                                <li
                                    key={row.row_id}
                                    className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-5 py-3 text-sm sm:grid-cols-[minmax(0,1fr)_auto_auto]"
                                >
                                    <div className="min-w-0">
                                        <strong className="font-medium">
                                            {row.name}
                                        </strong>
                                        <div className="text-xs text-muted-foreground">
                                            {row.code}
                                        </div>
                                    </div>
                                    <span className="font-semibold tabular-nums">
                                        {money(row.net)}
                                    </span>
                                    <Button
                                        className="col-span-2 min-h-11 justify-self-start px-0 sm:col-span-1"
                                        type="button"
                                        variant="link"
                                        aria-label={`Add bank details for ${row.name}`}
                                        onClick={() => setRecipient(row)}
                                    >
                                        Add bank details
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    </Panel>
                )}
            </div>
            <Sheet
                open={recipient !== null}
                onOpenChange={(open) => {
                    if (!open) setRecipient(null);
                }}
            >
                {recipient && (
                    <SheetContent className="payroll-theme w-full overflow-y-auto sm:max-w-xl">
                        <div className="border-b p-5 pr-12">
                            <SheetTitle>
                                {recipient.account
                                    ? 'Correct beneficiary'
                                    : 'Add bank details'}
                            </SheetTitle>
                            <SheetDescription>
                                {recipient.name}
                                {recipient.account && ` · ${recipient.account}`}
                            </SheetDescription>
                        </div>
                        <CorrectionForm
                            run={run}
                            recipient={recipient}
                            date={paymentDate}
                            version={batch.version}
                            close={() => setRecipient(null)}
                        />
                    </SheetContent>
                )}
            </Sheet>
        </Workspace>
    );
}

function CorrectionForm({
    run,
    recipient,
    date,
    version,
    close,
}: {
    run: number;
    recipient: PaymentEmployee;
    date: string;
    version: string;
    close: () => void;
}) {
    const { id: team } = usePayrollTeam();
    const form = useForm({
        beneficiary: emptyBeneficiary,
        reason: '',
        payment_date: date,
        batch_version: version,
    });
    return (
        <form
            className="grid gap-4 px-5 pb-5"
            onSubmit={(event) => {
                event.preventDefault();
                form.transform((data) => ({
                    ...data,
                    payment_date: date,
                    batch_version: version,
                }));
                form.post(correct.url([team, run, recipient.row_id]), {
                    preserveScroll: true,
                    onSuccess: close,
                });
            }}
        >
            <p className="text-sm text-muted-foreground">
                Enter the full replacement details. An audit entry links the
                correction to this run. Previously downloaded files retain their
                original details.
            </p>
            <BeneficiaryFields
                value={form.data.beneficiary}
                onChange={(value) => form.setData('beneficiary', value)}
                errors={form.errors}
            />
            <Field
                id="beneficiary-reason"
                label="Correction reason"
                requirement="required"
                error={form.errors.reason}
            >
                <Input
                    id="beneficiary-reason"
                    required
                    aria-invalid={Boolean(form.errors.reason) || undefined}
                    aria-describedby={
                        form.errors.reason
                            ? 'beneficiary-reason-error'
                            : undefined
                    }
                    value={form.data.reason}
                    onChange={(event) =>
                        form.setData('reason', event.target.value)
                    }
                />
            </Field>
            <Errors
                errors={Object.fromEntries(
                    Object.entries(form.errors).filter(
                        ([field]) =>
                            field !== 'reason' &&
                            !field.startsWith('beneficiary.'),
                    ),
                )}
            />
            <Button
                className="justify-self-start"
                type="submit"
                disabled={form.processing}
            >
                Record correction
            </Button>
        </form>
    );
}
