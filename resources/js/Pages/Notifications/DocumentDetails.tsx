import { Link } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/Components/ui/dialog';
import { clock, DAY, dayOf, shortDate } from '@/Components/Notifications/dates';
import type { NotificationDocument } from '@/types';

const categories = { PR: 'Purchase request', PO: 'Purchase order', VCH: 'Voucher' };
function actionLabel(action: NotificationDocument['history'][number]) {
    switch (action.kind) {
        case 'endorse': return action.office ? 'Endorsed by ' + action.office : 'Endorsed';
        case 'receive': return action.recipient ? 'Received by ' + action.recipient : 'Received';
        case 'complete': return 'Completed';
        case 'hold': return 'Placed on hold';
        case 'cancel': return 'Cancelled';
        case 'bypass': return 'Workflow bypassed';
        default: return 'Document updated';
    }
}

interface Props {
    doc: NotificationDocument;
    userId: number;
    now: number;
    close: () => void;
}

export default function DocumentDetails({ doc, userId, now, close }: Props) {
    const due = doc.due_at ? Date.parse(doc.due_at) : null;
    const overall = doc.overall_due_at ? Date.parse(doc.overall_due_at) : null;
    const target = doc.deadline_kind === 'overall' || doc.deadline_kind === 'combined' ? 'Main step target'
        : doc.deadline_kind === 'substep' ? 'Substep target' : 'Step target';
    const pending = doc.status === 'In Progress' && !doc.received_at;
    const status = pending ? 'Awaiting receipt' : !due ? doc.status : due <= now ? 'Overdue'
        : dayOf(due) === dayOf(now) ? 'Due today' : dayOf(due) === dayOf(now) + DAY ? 'Due tomorrow' : doc.status;
    return <Dialog open onOpenChange={value => { if (!value) close(); }}>
        <DialogContent className="op-live-overlay nt-detail" overlayClassName="op-modal-overlay">
            <DialogHeader data-slot="dialog-header">
                <DialogTitle data-slot="dialog-title">{doc.purpose}</DialogTitle>
                <DialogDescription>{categories[doc.category]} · {doc.ref}</DialogDescription>
            </DialogHeader>
            <div className={'nt-status ' + (due && due < dayOf(now) + 2 * DAY ? 'nt-urgent' : '')}>
                <strong>{status}</strong>
                <span>{due ? doc.step + (doc.deadline_kind === 'step' ? ' due ' : ' · ') + shortDate(due) + ' at ' + clock(due) : pending ?
                    'The next step will appear when the office receives the document.' : 'No active deadline.'}</span>
            </div>
            <dl className="op-detail-facts">
                <div><dt>Current office</dt><dd>{doc.office ?? 'No current office'}</dd></div>
                {doc.main_office && <div><dt>Main office</dt><dd>{doc.main_office}</dd></div>}
                <div><dt>Assigned to</dt><dd>{doc.holder ?? 'Unassigned'}{doc.holder_id === userId && ' (you)'}</dd></div>
                {due && doc.target_days != null && <div><dt>{target}</dt><dd>{doc.target_days} business {doc.target_days === 1 ? 'day' : 'days'}</dd></div>}
                {overall && overall !== due && <div><dt>Overall deadline</dt><dd>{shortDate(overall)} at {clock(overall)}</dd></div>}
            </dl>
            {doc.history.length > 0 && <>
                <h3>Document history</h3>
                <ol className="op-route">
                    {doc.history.map(action => {
                        const at = Date.parse(action.at);
                        return <li key={action.id} className="is-complete">
                            <span className="op-route-dot"><Check aria-hidden="true" /></span>
                            <div><strong>{actionLabel(action)}</strong><small>{shortDate(at)}, {clock(at)}</small></div>
                        </li>;
                    })}
                    {pending && <li className="is-current"><span className="op-route-dot">{doc.history.length + 1}</span>
                        <div><strong>Awaiting receipt at {doc.office}</strong></div></li>}
                </ol>
            </>}
            <div className="nt-detail-bottom">
                <Button variant="ghost" onClick={close}>Close</Button>
                <Button asChild><Link href={doc.url ?? route('transactions.index', { reference_number: doc.ref })}>
                    {doc.url ? 'View document' : 'View transactions'}
                </Link></Button>
            </div>
        </DialogContent>
    </Dialog>;
}
