import { useRef, useState } from 'react';
import { Head, router, usePage } from '@inertiajs/react';
import { Ellipsis, Trash2 } from 'lucide-react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import { NotificationEntry } from '@/Components/Notifications/NotificationEntry';
import { dayOf, fmt, relativeDate } from '@/Components/Notifications/dates';
import { Button } from '@/Components/ui/button';
import { Switch } from '@/Components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/Components/ui/tabs';
import {
    DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
} from '@/Components/ui/dropdown-menu';
import {
    AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription,
    AlertDialogFooter, AlertDialogHeader, AlertDialogTitle, AlertDialogTrigger,
} from '@/Components/ui/alert-dialog';
import { useToast } from '@/Components/ui/use-toast';
import type { AppNotification, NotificationDocument, PageProps } from '@/types';
import { DeadlinePanel, DeadlineSheet } from './Deadlines';
import DocumentDetails from './DocumentDetails';

const categories = [
    ['all', 'All'], ['endorsed', 'My office'], ['assigned', 'Assigned to me'], ['deadlines', 'Due dates'],
];
const otherTypes = [
    ['received', 'Received'], ['completed', 'Completed'], ['overdue', 'Overdue'], ['out_of_workflow', 'Outside workflow'],
];

interface Props {
    inbox: {
        data: AppNotification[];
        current_page: number;
        last_page: number;
        total: number;
    };
    filters: { type: string; status: string };
    deadlines: NotificationDocument[];
    reminderDays: number;
    serverTime: string;
}

export default function Index({ inbox, filters, deadlines, reminderDays, serverTime }: Props) {
    const { auth: { user }, notifications } = usePage<PageProps>().props;
    const heading = useRef<HTMLHeadingElement>(null);
    const lastFocus = useRef<HTMLElement | null>(null);
    const [detail, setDetail] = useState<NotificationDocument | null>(null);
    const [selection, setSelection] = useState<string[] | null>(null);
    const [busy, setBusy] = useState(false);
    const { toast } = useToast();
    const now = Date.parse(serverTime);
    const unread = notifications?.unread_count ?? 0;
    const onlyUnread = filters.status === 'unread';
    const tab = categories.some(([key]) => key === filters.type) ? filters.type : 'all';
    const extra = otherTypes.find(([key]) => key === filters.type)?.[1];
    const groups = new Map<number, AppNotification[]>();
    for (const notice of inbox.data) {
        const day = dayOf(Date.parse(notice.created_at_raw));
        if (!groups.has(day)) groups.set(day, []);
        groups.get(day)!.push(notice);
    }

    const visit = (type: string, status: string, page = 1) => {
        setSelection(null);
        router.get(route('notifications.index'), { type, status, page }, {
            preserveState: true, replace: true, only: ['filters', 'inbox', 'notifications', 'serverTime', 'auth'],
        });
    };
    const post = (url: string, body = {}) => {
        setBusy(true);
        router.post(url, body, {
            preserveScroll: true, onFinish: () => setBusy(false), onSuccess: () => setSelection(null),
        });
    };
    const toggle = (notice: AppNotification) => post(route(notice.read_at ? 'notifications.markAsUnread' : 'notifications.markAsRead', notice.id));
    const view = (doc: NotificationDocument) => {
        lastFocus.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        setDetail(doc);
    };
    const close = () => {
        setDetail(null);
        requestAnimationFrame(() => {
            const target = lastFocus.current;
            if (target?.isConnected && target !== document.body) target.focus({ preventScroll: true });
            else heading.current?.focus({ preventScroll: true });
        });
    };
    const open = (notice: AppNotification) => {
        if (selection) {
            setSelection(selection.includes(notice.id) ? selection.filter(id => id !== notice.id) : [...selection, notice.id]);
            return;
        }
        if (!notice.read_at) toggle(notice);
        if (notice.document) view(notice.document);
        else toast({ description: 'This document is no longer available.' });
    };
    const calendar = {
        docs: deadlines, now, lead: reminderDays, view,
        setLead: (days: number) => router.put(route('notifications.reminders'), { days }, { preserveScroll: true }),
    };
    const filtered = filters.type !== 'all' || filters.status !== 'all';

    return <DashboardLayout title="Notifications" mainId="notifications-main" rootClassName="nt-root">
        <Head title="Notifications" />
        <main id="notifications-main" className="op-main" tabIndex={-1}>
            <div className="op-page-head">
                <div>
                    <h1 ref={heading} tabIndex={-1}>Notifications</h1>
                    <p><span className="nt-person">{user.name} · </span>{user.office?.name ?? 'No assigned office'}
                        <span className="nt-date"><span> · </span>{fmt(now, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })}</span>
                    </p>
                </div>
                <div className="nt-actions">
                    <Button variant="outline" onClick={() => post(route('notifications.markAllAsRead'))} disabled={!unread || busy}>Mark all as read</Button>
                    <DeadlineSheet {...calendar} />
                </div>
            </div>
            <div className="nt-columns">
                <section aria-label="Notification inbox" className="nt-panel nt-inbox" aria-busy={busy}>
                    <Tabs activationMode="manual" value={tab} onValueChange={value => visit(value, filters.status)}>
                        <div className="nt-filters">
                            <TabsList data-slot="tabs-list" aria-label="Notification type">
                                {categories.map(([key, label]) => <TabsTrigger data-slot="tabs-trigger" value={key} key={key}>{label}</TabsTrigger>)}
                            </TabsList>
                            <div className="nt-tools">
                                <label className="nt-only">
                                    <Switch checked={onlyUnread} onCheckedChange={checked => visit(filters.type, checked ? 'unread' : 'all')} aria-label="Unread only" />
                                    Unread only
                                </label>
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild><Button variant="ghost" size="icon" aria-label="More notification options"><Ellipsis /></Button></DropdownMenuTrigger>
                                    <DropdownMenuContent align="end" className="op-live-overlay nt-options">
                                        <DropdownMenuItem disabled={!inbox.data.length} onSelect={() => setSelection(selection ? null : [])}>{selection ? 'Cancel selection' : 'Select notifications'}</DropdownMenuItem>
                                        <DropdownMenuItem onSelect={() => visit(filters.type, filters.status === 'read' ? 'all' : 'read')}>{filters.status === 'read' ? 'Show read and unread' : 'Read only'}</DropdownMenuItem>
                                        <DropdownMenuSeparator />
                                        <DropdownMenuLabel>More filters</DropdownMenuLabel>
                                        {otherTypes.map(([key, label]) => <DropdownMenuItem key={key} onSelect={() => visit(key, filters.status)}>{label}</DropdownMenuItem>)}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </div>
                        </div>
                        {(extra || filters.status === 'read') && <div className="nt-bar">
                            <strong>{[extra, filters.status === 'read' && 'Read only'].filter(Boolean).join(' · ')}</strong>
                            <Button variant="link" onClick={() => visit('all', 'all')}>Clear filters</Button>
                        </div>}
                        {selection && <div className="nt-bar">
                            <strong>{selection.length} selected</strong>
                            <Button variant="ghost" onClick={() => setSelection(inbox.data.map(n => n.id))}>Select page</Button>
                            <Button variant="ghost" disabled={!selection.length || busy} onClick={() => post(route('notifications.bulk'), { action: 'read', ids: selection })}>Mark read</Button>
                            <AlertDialog>
                                <AlertDialogTrigger asChild><Button variant="ghost" size="icon" disabled={!selection.length || busy} aria-label="Delete selected"><Trash2 /></Button></AlertDialogTrigger>
                                <AlertDialogContent className="op-live-overlay">
                                    <AlertDialogHeader>
                                        <AlertDialogTitle>Delete selected notifications?</AlertDialogTitle>
                                        <AlertDialogDescription>This removes {selection.length} {selection.length === 1 ? 'notification' : 'notifications'} from your inbox. Documents stay in OPTS.</AlertDialogDescription>
                                    </AlertDialogHeader>
                                    <AlertDialogFooter>
                                        <AlertDialogCancel>Cancel</AlertDialogCancel>
                                        <AlertDialogAction onClick={() => post(route('notifications.bulk'), { action: 'delete', ids: selection })}>Delete</AlertDialogAction>
                                    </AlertDialogFooter>
                                </AlertDialogContent>
                            </AlertDialog>
                            <Button variant="ghost" onClick={() => setSelection(null)}>Cancel</Button>
                        </div>}
                        <TabsContent className="mt-0" value={tab}>
                            {[...groups].map(([day, notices]) => <section className="nt-group" key={day}>
                                <h2>{relativeDate(day, now)}</h2>
                                <ul>{notices.map(notice => <NotificationEntry key={notice.id} notice={notice}
                                    userId={user.id} now={now} disabled={busy} open={() => open(notice)}
                                    selected={selection?.includes(notice.id)} toggle={() => toggle(notice)} />)}</ul>
                            </section>)}
                            {!inbox.data.length && <div className="nt-empty" role="status">
                                <h3>{onlyUnread && !unread ? 'You’re all caught up' : filtered ? 'No matching notifications' : 'No notifications yet'}</h3>
                                <p>{filtered ? 'Try another filter or view all notifications.' : 'Office endorsements, assignments and due dates will appear here.'}</p>
                                {filtered && <Button variant="outline" onClick={() => visit('all', 'all')}>View all notifications</Button>}
                            </div>}
                        </TabsContent>
                    </Tabs>
                    {inbox.last_page > 1 && <nav className="nt-bar" aria-label="Inbox pages">
                        <Button variant="outline" disabled={inbox.current_page === 1} onClick={() => visit(filters.type, filters.status, inbox.current_page - 1)}>Previous</Button>
                        <span>Page {inbox.current_page} of {inbox.last_page}</span>
                        <Button variant="outline" disabled={inbox.current_page === inbox.last_page} onClick={() => visit(filters.type, filters.status, inbox.current_page + 1)}>Next</Button>
                    </nav>}
                </section>
                <DeadlinePanel {...calendar} />
            </div>
            <footer className="op-page-footer"><span>Local Government of Quezon, Bukidnon</span><span>Philippine time</span></footer>
        </main>
        {detail && <DocumentDetails doc={detail} userId={user.id} now={now} close={close} />}
    </DashboardLayout>;
}
