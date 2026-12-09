import type { TimelineSubstep } from '@/types/models';

export default function SubworkflowDetails({ substeps = [] }: { substeps?: (Omit<TimelineSubstep, 'id' | 'office'> & { office?: TimelineSubstep['office'] })[] }) {
    if (!substeps.length) return null;
    const completed = substeps.filter(step => step.status === 'completed').length;
    const tracked = substeps.some(step => step.status);
    return <details className="mt-3 rounded-md border p-3 text-sm">
        <summary className="cursor-pointer font-medium">Subworkflow · {tracked ? `${completed}/${substeps.length} complete` : `${substeps.length} substeps`} · {substeps.reduce((sum, step) => sum + step.expected_days, 0)} days allocated</summary>
        <div role="list" className="mt-3 space-y-3">
            {substeps.map(step => <div role="listitem" key={step.step_order} className="border-l-2 pl-3">
                <div className="font-medium">{step.step_order}. {step.office?.name ?? 'Office unavailable'}</div>
                <div className="text-xs text-muted-foreground">{step.expected_days} business {step.expected_days === 1 ? 'day' : 'days'}{step.status ? ` · ${step.status === 'completed' ? 'Completed' : step.status === 'current' ? 'Current substep' : 'Upcoming'}` : ''}{step.eta ? ` · Due ${step.eta}` : ''}{step.is_overdue ? ' · Overdue' : ''}</div>
            </div>)}
        </div>
    </details>;
}
