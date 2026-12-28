import { AlertTriangle, Bell, Check, CheckCircle2, Clock3, Inbox, Mail, MailOpen, UserRoundCheck } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/Components/ui/tooltip';
import type { AppNotification } from '@/types';
import { clock, dayOf, relativeDate, shortDate } from './dates';

function describe(notice: AppNotification, now: number, userId: number) {
    const { type, data, target: doc, message } = notice;
    const due = doc?.due_at ? Date.parse(doc.due_at) : null;
    const when = due ? shortDate(due) + ' at ' + clock(due) : null;
    switch (type) {
        case 'endorsed':
            return [Inbox, 'office', 'Endorsed to your office', data.from_office_name ? 'From ' + data.from_office_name : 'Office endorsement'] as const;
        case 'assigned':
            return [UserRoundCheck, 'personal', 'Assigned to you',
                doc && doc.holder_id !== userId ? 'Assignment ended' :
                when ? doc?.step + ' · Due ' + when : notice.document?.status ?? 'Personal assignment'] as const;
        case 'due_soon': {
            // The server matches the original target across handoffs and returns.
            if (!due || !doc) {
                const original = typeof data.due_at === 'string' ? Date.parse(data.due_at) : null;
                const title = typeof data.deadline_label === 'string' && data.deadline_kind !== 'step'
                    ? data.deadline_label : 'Workflow reminder';
                return [Clock3, 'deadline', title, original ? 'Original target · ' + shortDate(original) + ' at ' + clock(original) : message] as const;
            }
            const label = relativeDate(due, now);
            const overall = doc.deadline_kind === 'overall' || doc.deadline_kind === 'combined';
            const status = due <= now ? ' overdue' : overall ? ' · ' + label
                : ' due ' + (['Today', 'Tomorrow'].includes(label) ? label.toLowerCase() : shortDate(due));
            const recipient = doc.deadline_kind !== 'step' && doc.deadline_office ? doc.deadline_office
                : doc.holder_id === userId ? 'Assigned to you' : 'Your office';
            return [Clock3, 'deadline', doc.step + status, when + ' · ' + recipient] as const;
        }
        case 'received':
            return [Inbox, 'office', 'Document received', data.received_by_name ? 'Received by ' + data.received_by_name : message] as const;
        case 'completed':
            return [CheckCircle2, 'personal', 'Document completed', data.completed_by_name ? 'Completed by ' + data.completed_by_name : message] as const;
        case 'out_of_workflow':
            return [AlertTriangle, 'deadline', 'Outside the workflow', message] as const;
        case 'overdue':
            return [Clock3, 'deadline', 'Overdue notice', message] as const;
        default:
            return [Bell, 'office', 'Document update', message] as const;
    }
}

interface Props {
    notice: AppNotification;
    userId: number;
    now: number;
    disabled: boolean;
    selected?: boolean;
    open: () => void;
    toggle?: () => void;
}

export function NotificationEntry({ notice, userId, now, disabled, selected, open, toggle }: Props) {
    const [Icon, kind, title, context] = describe(notice, now, userId);
    const action = notice.read_at ? 'Mark as unread' : 'Mark as read';
    const at = Date.parse(notice.created_at_raw);
    const ref = String(notice.data.reference_number ?? '');
    const purpose = String(notice.data.purpose ?? '');
    return <li className={'nt-item ' + (notice.read_at ? 'read' : 'unread')}>
        <Button variant="ghost" className="nt-open" aria-pressed={selected} onClick={open} disabled={disabled}>
            <span className={'nt-category ' + kind} aria-hidden="true">{selected ? <Check /> : <Icon />}</span>
            <span className="nt-copy">
                <span className="nt-title">
                    <strong>{title}</strong>
                    {!notice.read_at && <span className="nt-new"><span className="sr-only">Unread</span></span>}
                </span>
                {(ref || purpose) && <span className="nt-purpose"><b>{ref}</b>{ref && purpose && ' · '}{purpose}</span>}
                <span className="nt-meta">{context}</span>
            </span>
            <time dateTime={notice.created_at_raw}>{!toggle && dayOf(at) !== dayOf(now) ? shortDate(at) : clock(at)}</time>
        </Button>
        {toggle && selected === undefined && <Tooltip>
            <TooltipTrigger asChild><Button variant="ghost" size="icon" className="nt-toggle" disabled={disabled}
                aria-label={action + ' · ' + ref} onClick={toggle}>
                {notice.read_at ? <Mail aria-hidden="true" /> : <MailOpen aria-hidden="true" />}
            </Button></TooltipTrigger>
            <TooltipContent>{action}</TooltipContent>
        </Tooltip>}
    </li>;
}
