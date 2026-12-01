import { useId } from 'react';
import { Field } from '@/components/payroll/workspace';
import { Input } from '@/components/ui/input';

export type Beneficiary = {
    name: string;
    bank: string;
    account: string;
    id_type: string;
    id_number: string;
};

export const emptyBeneficiary: Beneficiary = {
    name: '',
    bank: '',
    account: '',
    id_type: '',
    id_number: '',
};

const labels: Record<keyof Beneficiary, string> = {
    name: 'Beneficiary name',
    bank: 'Malaysian bank name',
    account: 'Account number',
    id_type: 'Identity document type',
    id_number: 'Identity document number',
};

export function BeneficiaryFields({
    value,
    onChange,
    errors,
}: {
    value: Beneficiary;
    onChange: (value: Beneficiary) => void;
    errors: Partial<Record<`beneficiary.${keyof Beneficiary}`, string>>;
}) {
    const prefix = useId();
    return (
        <div className="grid gap-3 sm:grid-cols-2">
            {(Object.entries(labels) as [keyof Beneficiary, string][]).map(
                ([key, label]) => {
                    const id = `${prefix}-${key}`;
                    const error = errors[`beneficiary.${key}`];
                    return (
                        <Field
                            key={key}
                            id={id}
                            label={label}
                            requirement="required"
                            error={error}
                        >
                            <Input
                                id={id}
                                autoComplete="off"
                                required
                                aria-invalid={Boolean(error) || undefined}
                                aria-describedby={
                                    error ? `${id}-error` : undefined
                                }
                                inputMode={
                                    key === 'account' ? 'numeric' : undefined
                                }
                                value={value[key]}
                                onChange={(event) =>
                                    onChange({
                                        ...value,
                                        [key]: event.target.value,
                                    })
                                }
                            />
                        </Field>
                    );
                },
            )}
        </div>
    );
}
