import SubworkflowDetails from '@/Components/SubworkflowDetails';
import { useId, useState, type FormEvent } from 'react';
import { Link, router, useForm } from '@inertiajs/react';
import { ArrowRight, ArrowUpRight, ChevronRight, FileText, TriangleAlert } from 'lucide-react';
import Checkbox from '@/Components/Checkbox';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { PhpAmountInput } from '@/Components/Forms/PhpAmountInput';
import { Combo, Field, OfficeLabel } from './DocumentControls';
import { DocumentFrame, ProcurementContext } from './DocumentFrame';
import { documentNames, documentRoutes, documentReferencePrefix, type EditorProps } from './types';

export default function DocumentEditor({ kind, procurement: suppliedProcurement, record, purchaseRequest, purchaseOrder, fundTypes = [], suppliers = [], workflows = [], workflowPreview, referenceNumbering }: EditorProps) {
    const id = useId();
    const editing = !!record;
    const transaction = record?.transaction;
    const procurement = suppliedProcurement ?? transaction?.procurement;
    const [override, setOverride] = useState(false);
    const [modal, setModal] = useState<'route' | 'discard' | null>(null);
    const { data, setData, post, put, processing, errors, isDirty } = useForm({
        fund_type_id: String(record?.fund_type_id ?? ''), supplier_id: String(record?.supplier_id ?? ''),
        contract_price: String(record?.contract_price ?? ''), payee: record?.payee ?? '',
        workflow_id: transaction?.workflow_id ?? null as number | null,
        ref_year: referenceNumbering?.year ?? String(new Date().getFullYear()), ref_month: referenceNumbering?.month ?? String(new Date().getMonth()+1).padStart(2, '0'),
        is_continuation: transaction?.is_continuation ?? false, manual_reference: false, reference_number: transaction?.reference_number ?? '',
    });
    if (!procurement) return null;
    const path = documentRoutes[kind];
    const title = (editing ? 'Edit ' : 'New ')+documentNames[kind].toLowerCase();
    const returnUrl = editing ? route(path+'.show', record.id) : route('procurements.show', procurement.id);
    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (editing) put(route(path+'.update', record.id));
        else post(route('procurements.'+path+'.store', procurement.id));
    };
    const manual = editing ? override : data.manual_reference;
    const fund = fundTypes.find(option => String(option.id) === data.fund_type_id);
    const prefix = documentReferencePrefix(kind, procurement.end_user?.abbreviation, fund?.abbreviation, data.is_continuation);
    const suggestedReference = [prefix, data.ref_year, data.ref_month, referenceNumbering?.next_number ?? '…'].join('-');
    const reference = editing && !manual ? transaction!.reference_number : manual ? data.reference_number : suggestedReference;
    const example = [prefix, data.ref_year, data.ref_month, referenceNumbering?.next_number ?? '001'].join('-');
    const manualHint = prefix.includes('…')
        ? kind === 'PR' && !fund ? 'Select a fund to see the required PR format.' : 'The requesting office needs an abbreviation.'
        : `Use ${prefix}-YYYY-MM-NNN, for example ${example}.`;
    const workflow = editing ? transaction?.workflow : workflows.find(item => item.id === data.workflow_id);
    const routeSteps = workflow ? [...workflow.steps].sort((a,b) => a.step_order-b.step_order).map(step => ({ step_order: step.step_order, office: step.office, expected_days: step.expected_days, substeps: step.substeps })) : (workflowPreview?.steps ?? []).map(step => ({ step_order: step.step_order, office: { name: step.office_name, abbreviation: step.office_abbreviation }, expected_days: step.expected_days, substeps: step.substeps }));
    const routeName = workflow?.name ?? workflowPreview?.workflow_name ?? (editing ? 'Assigned workflow is unchanged' : 'No usable workflow available');
    const noWorkflow = !editing && !workflows.length && !workflowPreview;
    const fieldId = (key: string) => id+'-'+key;
    const errorProps = (key: keyof typeof data) => ({ 'aria-invalid': !!errors[key], 'aria-describedby': errors[key] ? fieldId(key)+'-error' : undefined });
    const fundUnavailable = editing && kind === 'PR' && record.fund_type?.deleted_at;
    return <DocumentFrame kind={kind} procurement={procurement} title={title} description={editing ? 'Update document details while preserving its office route and processing history.' : 'Link this '+documentNames[kind].toLowerCase()+' to the procurement and choose its office route.'}>
        {fundUnavailable && <div className="dw-notice" role="alert"><TriangleAlert/><div><strong>The assigned fund type is no longer active.</strong><p>Choose an active fund before saving.</p></div></div>}
        {noWorkflow && <div className="dw-notice" role="alert"><TriangleAlert/><div><strong>No default workflow is available.</strong><p>You can create this document without a route. An administrator can configure a workflow using active SSO offices.</p></div></div>}
        <div className="dw-grid"><form className="dw-panel dw-editor" onSubmit={submit} aria-busy={processing}><fieldset disabled={processing}>
            <section className="dw-form-section"><header><h2>Document details</h2><p>{kind === 'PR' ? 'Identify the fund and purchase request.' : kind === 'PO' ? 'Choose the supplier and record the agreed contract price.' : 'Record the voucher payee.'} Fields marked * are required.</p></header><div className="dw-form-grid">
                {kind === 'PR' && <Field id={fieldId('fund_type_id')} label="Fund type" required error={errors.fund_type_id}><Combo id={fieldId('fund_type_id')} label="Fund type" value={data.fund_type_id} onChange={value => setData('fund_type_id', value)} options={fundTypes.map(fund => ({ value: String(fund.id), label: fund.name+' ('+fund.abbreviation+')' }))} placeholder="Select a fund" error={errors.fund_type_id}/></Field>}
                {kind === 'PO' && <><Field id={fieldId('supplier_id')} label="Supplier" required error={errors.supplier_id} hint="Choose from the existing supplier directory."><Combo id={fieldId('supplier_id')} label="Supplier" value={data.supplier_id} onChange={value => setData('supplier_id', value)} options={suppliers.map(supplier => ({ value: String(supplier.id), label: supplier.name }))} placeholder="Search suppliers" error={errors.supplier_id}/></Field><Field id={fieldId('contract_price')} label="Contract price (PHP)" required error={errors.contract_price}><PhpAmountInput id={fieldId('contract_price')} value={data.contract_price} onValueChange={value => setData('contract_price', value)} required {...errorProps('contract_price')}/></Field></>}
                {kind === 'VCH' && <Field id={fieldId('payee')} label="Payee" required error={errors.payee}><Input id={fieldId('payee')} value={data.payee} onChange={event => setData('payee', event.target.value)} maxLength={255} placeholder="Enter the payee's name" required {...errorProps('payee')}/></Field>}
            </div></section>
            <section className="dw-form-section"><header><h2>Document reference</h2><p>{editing ? kind === 'PR' ? 'The assigned PR reference is fixed after creation.' : 'The assigned reference stays unchanged unless you use an office-issued override.' : 'Automatic numbering is the default. Use an office-issued reference when needed.'}</p></header>
                {!(editing && kind === 'PR') && <label className="dw-check"><Checkbox checked={manual} onChange={event => { const checked = event.target.checked; if (editing) { setOverride(checked); if (!checked) setData('reference_number', transaction!.reference_number); } else setData('manual_reference', checked); }}/>Use an office-issued reference number</label>}
                {kind !== 'VCH' && (!editing || (kind === 'PO' && manual)) && <label className="dw-check"><Checkbox checked={data.is_continuation} onChange={event => setData('is_continuation', event.target.checked)}/>Continuation from a previous year</label>}
                {manual ? <Field id={fieldId('reference_number')} label="Office-issued reference number" required error={errors.reference_number} hint={manualHint}><Input id={fieldId('reference_number')} value={data.reference_number} onChange={event => setData('reference_number', event.target.value)} maxLength={100} required placeholder={example} aria-invalid={!!errors.reference_number} aria-describedby={[manualHint && fieldId('reference_number')+'-hint', errors.reference_number && fieldId('reference_number')+'-error'].filter(Boolean).join(' ') || undefined}/></Field> : editing ? <Field id={fieldId('reference_number')} label="Assigned reference" error={errors.reference_number}><Input id={fieldId('reference_number')} value={transaction!.reference_number} readOnly/></Field> : <>

                    <div className="dw-reference-fields"><Field id={fieldId('ref_year')} label="Year" required error={errors.ref_year} hint="Uses the current year."><Input id={fieldId('ref_year')} value={data.ref_year} disabled aria-describedby={fieldId('ref_year')+'-hint'}/></Field><Field id={fieldId('ref_month')} label="Month" required error={errors.ref_month}><Input id={fieldId('ref_month')} inputMode="numeric" maxLength={2} value={data.ref_month} onChange={event => setData('ref_month', event.target.value)} required {...errorProps('ref_month')}/></Field><Field id={fieldId('next_number')} label="Next number (estimate)"><Input id={fieldId('next_number')} value={referenceNumbering?.next_number ?? '…'} readOnly/></Field></div>
                </>}
                <div className="dw-reference-preview" aria-live="polite"><FileText/><div><span>{editing && !manual ? 'Assigned reference' : manual ? 'Office-issued reference' : 'Suggested reference'}</span><strong className={reference.includes('…') ? 'dw-reference-incomplete' : undefined}>{reference || 'Enter an office-issued reference'}</strong><small>{editing && !manual ? 'Editing does not allocate another number.' : kind === 'PR' ? 'Planning and OPTS share one PR sequence per year. The number is confirmed on save.' : manual ? 'The full reference must be unique.' : 'Final number assigned on save. Each document type restarts at 001 every year.'}</small></div></div>{!manual && errors.reference_number && <p className="dw-field-error mt-2" role="alert">{errors.reference_number}</p>}{(errors.manual_reference || errors.is_continuation) && <p className="dw-field-error mt-2" role="alert">{errors.manual_reference || errors.is_continuation}</p>}
            </section>
            <section className="dw-form-section"><header><h2>Workflow route</h2><p>Offices process the document in this order.</p></header>{!editing && <Field id={fieldId('workflow_id')} label="Assigned workflow" error={errors.workflow_id}><Combo id={fieldId('workflow_id')} label="Assigned workflow" value={data.workflow_id === null ? 'default' : String(data.workflow_id)} onChange={value => setData('workflow_id', value === 'default' ? null : Number(value))} options={[{ value: 'default', label: 'Use default workflow'+(workflowPreview ? ' · '+workflowPreview.total_steps+' offices' : '') }, ...workflows.map(item => ({ value: String(item.id), label: item.name }))]} placeholder="Choose a workflow" error={errors.workflow_id}/></Field>}<div className="dw-route-preview"><div><span>{routeName}</span>{routeSteps.length > 0 && <small>{routeSteps.length} offices · {routeSteps.reduce((total, step) => total+Number(step.expected_days), 0)} days target</small>}</div>{routeSteps.length > 0 && <Button type="button" variant="ghost" onClick={() => setModal('route')}>View full route<ArrowUpRight/></Button>}<ol>{routeSteps.map((step, index) => <li key={step.step_order}><span>{step.step_order}</span><OfficeLabel office={step.office}/>{index < routeSteps.length-1 && <ChevronRight/>}</li>)}</ol></div></section>
        </fieldset>{Object.entries(errors).filter(([key]) => !Object.keys(data).includes(key)).map(([key, message]) => <p key={key} className="dw-live-errors" role="alert">{message}</p>)}<footer className="dw-form-footer"><p>{editing ? 'Changes are saved to this document. Its processing history is retained.' : 'The document will be linked to this procurement and its assigned office workflow.'}</p><div><Button type="button" variant="outline" disabled={processing} onClick={() => isDirty ? setModal('discard') : router.visit(returnUrl)}>Cancel</Button><Button type="submit" disabled={processing}>{processing ? 'Saving…' : editing ? 'Save changes' : 'Create '+documentNames[kind].toLowerCase()}<ArrowRight/></Button></div></footer></form><aside className="dw-sidebar" aria-label="Document context"><ProcurementContext procurement={procurement}/>{kind !== 'PR' && (() => { const predecessor = kind === 'PO' ? purchaseRequest ?? procurement.purchase_request : purchaseOrder ?? procurement.purchase_order; const predecessorRoute = kind === 'PO' ? 'purchase-requests.show' : 'purchase-orders.show'; return <section className="dw-panel dw-prerequisite"><h2>Linked {kind === 'PO' ? 'purchase request' : 'purchase order'}</h2>{predecessor ? <><Link className="dw-text-link" href={route(predecessorRoute, predecessor.id)}>{predecessor.transaction?.reference_number ?? 'View linked document'}<ArrowUpRight/></Link><p>Linked to the same procurement.</p></> : <p>Not created yet.</p>}</section>; })()}</aside></div>
        <Dialog open={!!modal} onOpenChange={open => { if (!open) setModal(null); }}><DialogContent className="op-root op-live-overlay dw-dialog"><DialogHeader className="dw-dialog-header"><DialogTitle>{modal === 'route' ? 'Office workflow' : 'Discard unsaved changes?'}</DialogTitle><DialogDescription className="dw-dialog-description">{modal === 'route' ? routeName : 'Your entries have not been saved. Keep editing or return to the document.'}</DialogDescription></DialogHeader>{modal === 'route' ? <ol className="dw-route">{routeSteps.map(step => <li key={step.step_order}><span className="dw-route-node">{step.step_order}</span><div><strong>{step.office?.name ?? 'Office unavailable'}</strong><small>{step.expected_days} days target</small><SubworkflowDetails substeps={step.substeps}/></div></li>)}</ol> : <DialogFooter className="dw-dialog-footer"><Button variant="outline" onClick={() => setModal(null)}>Keep editing</Button><Button onClick={() => router.visit(returnUrl)}>Discard changes</Button></DialogFooter>}</DialogContent></Dialog>
    </DocumentFrame>;
}
