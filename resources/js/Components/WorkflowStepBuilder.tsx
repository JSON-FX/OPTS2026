import { Office } from '@/types/models';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/Components/ui/select';
import { Plus, X, ChevronUp, ChevronDown, Star } from 'lucide-react';

export interface SubstepData {
    office_id: number | null;
    expected_days: number;
    action_taken_id: number | null;
}
export interface StepData extends SubstepData { substeps?: SubstepData[]; }
interface ActionTakenOption { id: number; description: string; }
interface Props {
    steps: StepData[];
    offices: Office[];
    actionTakenOptions?: ActionTakenOption[];
    onChange: (steps: StepData[]) => void;
    errors?: Record<string, string>;
    disabled?: boolean;
}

export default function WorkflowStepBuilder({ steps, offices, actionTakenOptions = [], onChange, errors = {}, disabled = false }: Props) {
    const emptyStep = (): StepData => ({ office_id: null, expected_days: 1, action_taken_id: null, substeps: [] });
    const replace = (index: number, step: StepData) => onChange(steps.map((item, i) => i === index ? step : item));
    const update = (index: number, field: keyof SubstepData, value: number | null) => {
        const step = { ...steps[index], [field]: value };
        if (field === 'office_id' && step.substeps?.length) {
            step.substeps = step.substeps.map((child, i) => i === 0 ? { ...child, office_id: value } : child);
        }
        replace(index, step);
    };
    const children = (index: number, substeps: SubstepData[]) => replace(index, { ...steps[index], substeps });
    const move = <T,>(items: T[], index: number, offset: number): T[] => {
        const next = [...items];
        [next[index], next[index + offset]] = [next[index + offset], next[index]];
        return next;
    };
    const fields = (row: SubstepData, prefix: string, change: (field: keyof SubstepData, value: number | null) => void, lockOffice = false) => (
        <div className="grid flex-1 gap-3 sm:grid-cols-3">
            <div className="space-y-1">
                <Label htmlFor={`${prefix}.office_id`}>Endorsing office</Label>
                <Select disabled={disabled || lockOffice} value={row.office_id?.toString() ?? ''} onValueChange={value => change('office_id', Number(value))}>
                    <SelectTrigger id={`${prefix}.office_id`} aria-invalid={!!errors[`${prefix}.office_id`]}><SelectValue placeholder="Select office" /></SelectTrigger>
                    <SelectContent>{offices.map(office => <SelectItem key={office.id} value={String(office.id)}>{office.abbreviation || office.name}</SelectItem>)}</SelectContent>
                </Select>
                {errors[`${prefix}.office_id`] && <p role="alert" className="text-xs text-destructive">{errors[`${prefix}.office_id`]}</p>}
            </div>
            <div className="space-y-1">
                <Label htmlFor={`${prefix}.expected_days`}>Required business days</Label>
                <Input id={`${prefix}.expected_days`} type="number" min={1} step={1} value={row.expected_days} onChange={event => change('expected_days', Number(event.target.value))} aria-invalid={!!errors[`${prefix}.expected_days`]} />
                {errors[`${prefix}.expected_days`] && <p role="alert" className="text-xs text-destructive">{errors[`${prefix}.expected_days`]}</p>}
            </div>
            <div className="space-y-1">
                <Label htmlFor={`${prefix}.action_taken_id`}>Default action</Label>
                <Select disabled={disabled} value={row.action_taken_id?.toString() ?? 'none'} onValueChange={value => change('action_taken_id', value === 'none' ? null : Number(value))}>
                    <SelectTrigger id={`${prefix}.action_taken_id`}><SelectValue placeholder="No default" /></SelectTrigger>
                    <SelectContent><SelectItem value="none">No default</SelectItem>{actionTakenOptions.map(action => <SelectItem key={action.id} value={String(action.id)}>{action.description}</SelectItem>)}</SelectContent>
                </Select>
                {errors[`${prefix}.action_taken_id`] && <p role="alert" className="text-xs text-destructive">{errors[`${prefix}.action_taken_id`]}</p>}
            </div>
        </div>
    );
    return <fieldset disabled={disabled} className="min-w-0 space-y-4">
        <div className="flex items-center justify-between"><h3 className="text-lg font-medium">Workflow Steps</h3><Button type="button" variant="outline" size="sm" onClick={() => onChange([...steps, emptyStep()])}><Plus className="mr-2 h-4 w-4" />Add Step</Button></div>
        {errors.steps && <p role="alert" className="text-sm text-destructive">{errors.steps}</p>}
        {steps.map((step, index) => {
            const substeps = step.substeps ?? [];
            const allocated = substeps.reduce((total, child) => total + child.expected_days, 0);
            const mismatch = substeps.length > 0 && allocated !== step.expected_days;
            return <section key={index} className="rounded-lg border bg-card p-4 space-y-4" aria-label={`Main step ${index + 1}`}>
                <div className="flex items-center justify-between gap-2"><h4 className="font-medium">Step {index + 1}{index === steps.length - 1 && <span className="ml-2 inline-flex items-center gap-1 text-sm text-amber-700"><Star className="h-3 w-3" />Final</span>}</h4><div className="flex gap-1">
                    <Button type="button" variant="ghost" size="icon" aria-label={`Move step ${index + 1} up`} disabled={index === 0} onClick={() => onChange(move(steps, index, -1))}><ChevronUp className="h-4 w-4" /></Button>
                    <Button type="button" variant="ghost" size="icon" aria-label={`Move step ${index + 1} down`} disabled={index === steps.length - 1} onClick={() => onChange(move(steps, index, 1))}><ChevronDown className="h-4 w-4" /></Button>
                    <Button type="button" variant="ghost" size="icon" aria-label={`Remove step ${index + 1}`} disabled={steps.length <= 2} onClick={() => onChange(steps.filter((_, i) => i !== index))}><X className="h-4 w-4" /></Button>
                </div></div>
                {fields(step, `steps.${index}`, (field, value) => update(index, field, value))}
                {substeps.length > 0 ? <div className="border-l-2 pl-4 space-y-4">
                    <div className="flex flex-wrap items-center justify-between gap-2"><div><h5 className="font-medium">Subworkflow</h5><p aria-live="polite" className={`text-sm ${mismatch ? 'text-destructive' : 'text-muted-foreground'}`}>{allocated} of {step.expected_days} days allocated</p></div><Button type="button" variant="ghost" size="sm" onClick={() => children(index, [])}>Remove subworkflow</Button></div>
                    <p className="text-xs text-muted-foreground">Starts at the main office. All substeps share its fixed deadline.</p>
                    {errors[`steps.${index}.substeps`] && <p role="alert" className="text-sm text-destructive">{errors[`steps.${index}.substeps`]}</p>}
                    {mismatch && <p role="alert" className="text-sm text-destructive">Allocate exactly {step.expected_days} business days across these substeps.</p>}
                    {substeps.map((child, childIndex) => <div key={childIndex} className="space-y-2 border-t pt-3" aria-label={`Substep ${index + 1}.${childIndex + 1}`}>
                        <div className="flex items-center justify-between"><span className="text-sm font-medium">{index + 1}.{childIndex + 1}{childIndex === 0 ? ' · Main office' : ''}</span><div className="flex gap-1">
                            <Button type="button" variant="ghost" size="icon" aria-label={`Move substep ${index + 1}.${childIndex + 1} up`} disabled={childIndex <= 1} onClick={() => children(index, move(substeps, childIndex, -1))}><ChevronUp className="h-4 w-4" /></Button>
                            <Button type="button" variant="ghost" size="icon" aria-label={`Move substep ${index + 1}.${childIndex + 1} down`} disabled={childIndex === 0 || childIndex === substeps.length - 1} onClick={() => children(index, move(substeps, childIndex, 1))}><ChevronDown className="h-4 w-4" /></Button>
                            <Button type="button" variant="ghost" size="icon" aria-label={`Remove substep ${index + 1}.${childIndex + 1}`} disabled={childIndex === 0} onClick={() => children(index, substeps.filter((_, i) => i !== childIndex))}><X className="h-4 w-4" /></Button>
                        </div></div>
                        {fields(child, `steps.${index}.substeps.${childIndex}`, (field, value) => children(index, substeps.map((item, i) => i === childIndex ? { ...item, [field]: value } : item)), childIndex === 0)}
                    </div>)}
                    <Button type="button" variant="outline" size="sm" onClick={() => children(index, [...substeps, { office_id: null, expected_days: 1, action_taken_id: null }])}><Plus className="mr-2 h-4 w-4" />Add substep</Button>
                </div> : <Button type="button" variant="outline" size="sm" onClick={() => children(index, [{ office_id: step.office_id, expected_days: step.expected_days, action_taken_id: step.action_taken_id }])}><Plus className="mr-2 h-4 w-4" />Add subworkflow</Button>}
            </section>;
        })}
        <p className="text-sm text-muted-foreground">Total: {steps.length} main steps, {steps.reduce((total, step) => total + step.expected_days, 0)} expected days</p>
    </fieldset>;
}
