import type { SsoRole, Office } from './models';

export interface User {
    id: number;
    name: string;
    email: string | null;
    sso_role: SsoRole | null;
    sso_role_label: string | null;
    can_process_transactions: boolean;
    can_administer: boolean;
    email_verified_at?: string;
    office_id?: number;
    is_active: boolean;
    sso_uuid?: string;
    sso_position?: string;
    last_sso_login_at?: string;
    selected_year?: number;
    office?: Office;
}

export interface NotificationDocument {
    id: number;
    ref: string;
    category: 'PR' | 'PO' | 'VCH';
    purpose: string;
    status: string;
    office: string | null;
    holder: string | null;
    holder_id: number | null;
    received_at: string | null;
    due_at: string | null;
    deadline_kind: 'step' | 'substep' | 'overall' | 'combined' | null;
    deadline_office: string | null;
    main_office: string | null;
    overall_due_at: string | null;
    step: string;
    step_id: number | null;
    substep_id: number | null;
    target_days: number | null;
    url: string | null;
    history: {
        id: number;
        kind: string;
        office: string | null;
        recipient: string | null;
        at: string;
    }[];
}

export interface AppNotification {
    id: string;
    type: string;
    message: string;
    read_at: string | null;
    created_at: string;
    created_at_raw: string;
    document: NotificationDocument | null;
    target: Pick<NotificationDocument, 'due_at' | 'holder_id' | 'step' | 'step_id' | 'substep_id' | 'deadline_kind' | 'deadline_office'> | null;
    data: Record<string, unknown>;
}

export interface NotificationsData {
    server_time: string;
    unread_count: number;
    recent: AppNotification[];
}

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    auth: {
        user: User;
    };
    flash?: {
        success?: string;
        error?: string;
    };
    pendingReceiptsCount?: number;
    selectedYear: number;
    availableYears: number[];
    notifications?: NotificationsData;
};
