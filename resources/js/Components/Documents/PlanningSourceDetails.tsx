import { useState } from 'react';
import { ChevronDown, ChevronUp } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/Components/ui/collapsible';
import { Table, TableBody, TableCaption, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/Components/ui/table';
import { money, type PlanningSource } from './types';

export default function PlanningSourceDetails({ snapshot }: { snapshot: PlanningSource }) {
    const [open, setOpen] = useState(true);
    const { source, items, amount_centavos } = snapshot;
    const allocations = new Map(source.allocations?.map(allocation => [allocation.app_entry_id, allocation]));
    return <Collapsible open={open} onOpenChange={setOpen} className="dw-panel">
        <header className="dw-panel-head">
            <div><h2>Items from Procurement Planning</h2><p>{items.length} {items.length === 1 ? 'item' : 'items'} registered with this purchase request.</p></div>
            <CollapsibleTrigger asChild><Button variant="outline">{open ? 'Hide details' : 'Show details'}{open ? <ChevronUp aria-hidden="true"/> : <ChevronDown aria-hidden="true"/>}</Button></CollapsibleTrigger>
        </header>
        <CollapsibleContent>
            <dl className="dw-document-facts">
                {snapshot.epa_status && <div><dt>Early Procurement Activity</dt><dd>{snapshot.epa_status === 'held' ? 'Award restricted' : 'Restriction released'}<small>{snapshot.epa_status === 'held' ? 'Only classified pre-award work may proceed. Purchase orders and vouchers require release by BAC Secretariat.' : `Final APP #${snapshot.release?.final_app_id} v${snapshot.release?.final_app_version} · ${snapshot.release?.funding_reference} · effective ${snapshot.release?.funding_effective_on}`}</small></dd></div>}
                {!!snapshot.epa_revision && <div><dt>Final APP reconciliation</dt><dd>Revision {snapshot.epa_revision}<small>Original registered amount {money((snapshot.original_amount_centavos ?? 0) / 100)}</small></dd></div>}
                <div><dt>Source APP</dt><dd>APP #{source.app_id ?? 'Not recorded'} · Version {source.app_version ?? 'Not recorded'}<small>FY {source.fiscal_year ?? 'Not recorded'}</small></dd></div>
                {!source.allocations?.length && <div><dt>Source PPMP</dt><dd>PPMP #{source.ppmp_id ?? 'Not recorded'} · Version {source.ppmp_version ?? 'Not recorded'}<small>Project #{source.project_id ?? 'Not recorded'}</small></dd></div>}
                <div><dt>{snapshot.is_consolidated ? 'Consolidating office' : 'End-user office'}</dt><dd>{source.office_name ?? source.office_abbreviation ?? 'Not recorded'}</dd></div>
                {!!source.purchasing_amendment_ids?.length && <div><dt>Purchasing review references</dt><dd>{source.purchasing_amendment_ids.map(id => `#${id}`).join(', ')}<small>Saved with the registered item details.</small></dd></div>}
                {!source.allocations?.length && <div><dt>Funding / charging</dt><dd>{source.funding || 'Not recorded'}</dd></div>}
                {!source.allocations?.length && <div><dt>Procurement mode</dt><dd>{source.mode || 'Not recorded'}</dd></div>}
            </dl>
            {!!source.allocations?.length && <section aria-label="Approved source allocations" className="px-6 pb-5">
                <h3>{snapshot.epa_status ? 'Original Indicative APP allocations' : 'Approved sources'}</h3>
                <Table><TableHeader><TableRow><TableHead>PPMP / project</TableHead><TableHead>Funding / charging</TableHead><TableHead>Procurement mode</TableHead><TableHead className="text-right">Requested amount</TableHead></TableRow></TableHeader>
                    <TableBody>{source.allocations.map(allocation => <TableRow key={allocation.app_entry_id}>
                        <TableCell>{allocation.project_title || `Project #${allocation.project_id}`}{snapshot.is_consolidated && <small className="block">{allocation.office_name}</small>}<small className="block">PPMP #{allocation.ppmp_id} · Version {allocation.ppmp_version}</small></TableCell>
                        <TableCell>{allocation.funding || 'Not recorded'}</TableCell><TableCell>{allocation.mode || 'Not recorded'}</TableCell>
                        <TableCell className="text-right">{money(allocation.amount_centavos / 100)}</TableCell>
                    </TableRow>)}</TableBody>
                </Table>
            </section>}
            <Table>
                <TableCaption className="px-6 pb-5 text-left">{snapshot.epa_revision ? 'Planning details confirmed during Final APP reconciliation.' : 'Saved Planning details at registration.'} OPTS processing and document signatures remain separate.</TableCaption>
                <TableHeader><TableRow><TableHead className="min-w-64">Item / specification</TableHead><TableHead>Unit</TableHead><TableHead className="text-right">Quantity</TableHead><TableHead className="text-right">Unit cost</TableHead><TableHead className="text-right">Amount</TableHead></TableRow></TableHeader>
                <TableBody>{items.map((item, index) => <TableRow key={index}>
                    <TableCell className="whitespace-pre-wrap break-words align-top">{item.description}{item.source_app_entry_id && <small className="block">{snapshot.is_consolidated && allocations.get(item.source_app_entry_id)?.office_abbreviation + ' · '}APP allocation #{item.source_app_entry_id}</small>}</TableCell>
                    <TableCell className="align-top">{item.unit}</TableCell>
                    <TableCell className="text-right tabular-nums align-top">{item.quantity}</TableCell>
                    <TableCell className="whitespace-nowrap text-right tabular-nums align-top">{money(item.unit_cost_centavos / 100)}</TableCell>
                    <TableCell className="whitespace-nowrap text-right tabular-nums align-top">{money(item.total_centavos / 100)}</TableCell>
                </TableRow>)}</TableBody>
                {amount_centavos !== null && <TableFooter><TableRow><TableCell colSpan={4}>Total requested</TableCell><TableCell className="whitespace-nowrap text-right tabular-nums">{money(amount_centavos / 100)}</TableCell></TableRow></TableFooter>}
            </Table>
        </CollapsibleContent>
    </Collapsible>;
}
