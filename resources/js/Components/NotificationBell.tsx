import { useState, useEffect, useRef } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/Components/ui/popover';
import { NotificationEntry } from '@/Components/Notifications/NotificationEntry';
import { ToastAction } from '@/Components/ui/toast';
import { useToast } from '@/Components/ui/use-toast';
import type { AppNotification, PageProps } from '@/types';

export function NotificationBell({ onViewDocument }: { onViewDocument?: (transactionId: number) => void } = {}) {
    const { notifications, auth } = usePage<PageProps>().props;
    const [isOpen, setIsOpen] = useState(false);
    const [pendingRead, setPendingRead] = useState<string | null>(null);
    const actionAfterClose = useRef<(() => void) | null>(null);
    const popoverContent = useRef<HTMLDivElement | null>(null);
    const unreadCount = notifications?.unread_count ?? 0;
    const recent = notifications?.recent ?? [];

    const { toast } = useToast();
    const previous = useRef(recent.map(item => item.id));
    useEffect(() => {
        const newest = recent[0];
        if (newest && !newest.read_at && !previous.current.includes(newest.id)) {
            toast({
                title: 'New notification',
                description: newest.message,
                action: <ToastAction altText="View document" onClick={() => handleNotificationClick(newest)}>View</ToastAction>,
            });
        }
        previous.current = recent.map(item => item.id);
    }, [recent, toast]);

    useEffect(() => {
        if (!auth.user) return;
        let refreshTimer: ReturnType<typeof setTimeout>;
        const refresh = () => {
            if (document.visibilityState !== 'visible') return;
            clearTimeout(refreshTimer);
            refreshTimer = setTimeout(() => {
                router.reload({ only: ['notifications', 'auth', 'pendingReceiptsCount', 'pendingDocuments',
                    'inbox', 'deadlines', 'reminderDays', 'serverTime'] });
            }, 200);
        };
        // Recover from missed socket messages, including devices waking from sleep.
        const poll = setInterval(refresh, window.Echo ? 300_000 : 60_000);
        document.addEventListener('visibilitychange', refresh);
        const name = `App.Models.User.${auth.user.id}`;
        try {
            window.Echo?.private(name).notification(refresh);
        } catch {
            // Polling remains available if the socket fails to initialize.
        }
        return () => {
            clearInterval(poll);
            clearTimeout(refreshTimer);
            document.removeEventListener('visibilitychange', refresh);
            window.Echo?.leave(name);
        };
    }, [auth.user?.id]);

    const handleMarkAllAsRead = () => {
        setPendingRead('all');
        router.post(route('notifications.markAllAsRead'), {}, {
            preserveScroll: true,
            onFinish: () => setPendingRead(null),
        });
    };

    const handleNotificationClick = (notification: AppNotification) => {
        // Only follow the server's known document paths on this application's origin.
        let destination = route('transactions.index', {
            reference_number: typeof notification.data.reference_number === 'string' ? notification.data.reference_number : undefined,
            category: ['PR', 'PO', 'VCH'].includes(String(notification.data.category)) ? String(notification.data.category) : undefined,
        });
        let documentAvailable = false;
        if (typeof notification.data.document_url === 'string') {
            try {
                const url = new URL(notification.data.document_url, window.location.origin);
                if (url.origin === window.location.origin && /^\/(purchase-requests|purchase-orders|vouchers)\/\d+\/?$/.test(url.pathname)) {
                    destination = url.pathname;
                    documentAvailable = true;
                }
            } catch {
                // Missing records still have a searchable transaction reference.
            }
        }
        const navigate = () => {
            const transactionId = notification.data.transaction_id;
            if (onViewDocument && documentAvailable && typeof transactionId === 'number' && Number.isSafeInteger(transactionId) && transactionId > 0) {
                if (popoverContent.current) {
                    actionAfterClose.current = () => onViewDocument(transactionId);
                    setIsOpen(false);
                } else {
                    // Escape or an outside click may have closed the menu during the read request.
                    onViewDocument(transactionId);
                }
            } else {
                setIsOpen(false);
                router.visit(destination);
            }
        };
        if (notification.read_at) {
            navigate();
            return;
        }
        setPendingRead(notification.id);
        router.post(route('notifications.markAsRead', notification.id), {}, {
            preserveScroll: true,
            onSuccess: navigate,
            onFinish: () => setPendingRead(null),
        });
    };

    return (
        <Popover open={isOpen} onOpenChange={setIsOpen} modal={false}>
            <PopoverTrigger asChild>
                <Button data-slot="button" data-notification-trigger variant="ghost" size="icon" className="op-notification-trigger relative" aria-label={`Notifications, ${unreadCount} unread`}>
                    <Bell className="h-5 w-5" aria-hidden="true" />
                    {unreadCount > 0 && (
                        <span aria-hidden="true" className="op-notification-count absolute -top-1 -right-1 flex h-5 min-w-[1.25rem] items-center justify-center rounded-full bg-red-500 px-1 text-[10px] font-bold text-white">
                            {unreadCount > 99 ? '99+' : unreadCount}
                        </span>
                    )}
                </Button>
            </PopoverTrigger>
            <PopoverContent ref={popoverContent} className="op-live op-live-overlay op-notification-dropdown nt-bell w-[390px] max-w-[calc(100vw-24px)] p-0" align="end" sideOffset={12} aria-label="Notifications" onCloseAutoFocus={(event) => {
                const action = actionAfterClose.current;
                if (action) {
                    event.preventDefault();
                    actionAfterClose.current = null;
                    action();
                }
            }}>
                <div className="nt-bell-head">
                    <h2>Notifications</h2>
                    <Button variant="ghost" size="sm" onClick={handleMarkAllAsRead} disabled={!unreadCount || pendingRead !== null}>
                        Mark all as read
                    </Button>
                </div>
                {!recent.length && <p className="nt-empty">No notifications yet</p>}
                <ul aria-busy={pendingRead !== null}>
                    {recent.map(notice => <NotificationEntry key={notice.id} notice={notice} userId={auth.user.id}
                        now={notifications ? Date.parse(notifications.server_time) : Date.now()} open={() => handleNotificationClick(notice)} disabled={pendingRead !== null} />)}
                </ul>
                <Button asChild variant="ghost" className="nt-view-all">
                    <Link href={route('notifications.index')} onClick={() => setIsOpen(false)}>View all notifications</Link>
                </Button>
            </PopoverContent>
        </Popover>
    );
}
