import type { DashboardDocumentAction } from "@/types/dashboard";

const actionLabels: Record<string, string> = {
    endorse: "Endorsed",
    receive: "Received",
    complete: "Completed",
    hold: "Placed on hold",
    cancel: "Cancelled",
    bypass: "Bypassed",
};

function actionLabel(action: DashboardDocumentAction, compact = false) {
    const label = actionLabels[action.action_type] ?? "Action recorded";
    const office = compact
        ? action.to_office?.abbreviation || action.to_office?.name
        : action.to_office?.name;
    if (office && action.action_type === "endorse") return `${label} to ${office}`;
    if (office && action.action_type === "receive") return `${label} at ${office}`;
    return label;
}

function ActionTime({ value }: { value: string | null }) {
    const date = value ? new Date(value) : null;
    if (!date || Number.isNaN(date.getTime())) return <span>Time unavailable</span>;
    const formatted = new Intl.DateTimeFormat("en-PH", {
        day: "numeric",
        month: "short",
        year: "numeric",
        hour: "numeric",
        minute: "2-digit",
    }).format(date);
    return <time dateTime={value!}>{formatted}</time>;
}

export function LatestDocumentAction({
    action,
}: {
    action: DashboardDocumentAction | null;
}) {
    return (
        <div className="op-latest-action">
            {action ? (
                <>
                    <strong>{actionLabel(action, true)}</strong>
                    <ActionTime value={action.occurred_at} />
                </>
            ) : (
                <span>No actions recorded</span>
            )}
        </div>
    );
}

export default function DocumentActivity({
    actions,
}: {
    actions: DashboardDocumentAction[];
}) {
    return (
        <section className="op-document-activity" aria-label="Recent document activity">
            <div className="op-document-activity-heading">
                <h4>Recent activity</h4>
                {actions.length > 0 && <span>Latest {actions.length} · Newest first</span>}
            </div>
            {actions.length ? (
                <ol>
                    {actions.map((action) => {
                        const office = action.action_type === "endorse"
                            ? action.from_office?.name
                            : action.to_office?.name ?? action.from_office?.name;
                        const context = [action.action_taken, action.notes, action.reason]
                            .filter((value): value is string => Boolean(value));
                        return (
                            <li key={action.id}>
                                <strong>{actionLabel(action)}</strong>
                                <p>{action.actor_name}{office ? ` · ${office}` : ""}</p>
                                <ActionTime value={action.occurred_at} />
                                {context.length > 0 && (
                                    <p className="op-action-context">{context.join(" · ")}</p>
                                )}
                            </li>
                        );
                    })}
                </ol>
            ) : (
                <p className="op-inline-empty">No actions recorded. Updates appear as this document is processed.</p>
            )}
        </section>
    );
}
