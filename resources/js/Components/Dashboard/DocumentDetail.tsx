import DocumentRouteSteps from "@/Components/DocumentRouteSteps";
import { documentRoute } from "@/lib/documentRoute";
import { Link } from "@inertiajs/react";
import {
    ArrowUpRight,
    CheckCircle2,
    Clock3,
    ShieldCheck,
    AlertTriangle,
} from "lucide-react";
import { Badge } from "@/Components/ui/badge";
import { Button } from "@/Components/ui/button";
import DocumentActivity from "./DocumentActivity";
import type {
    DashboardAttentionEntry,
    DashboardDocument,
} from "@/types/dashboard";

export const categoryLabels = {
    PR: "Purchase request",
    PO: "Purchase order",
    VCH: "Voucher",
};

export function DocumentStatus({ status }: { status: string }) {
    return (
        <Badge
            data-slot="badge"
            variant="outline"
            className={`op-badge op-status ${status === "Completed" ? "op-status-done" : status === "Cancelled" ? "op-status-cancelled" : "op-status-active"}`}
        >
            {status === "Completed" ? (
                <CheckCircle2 aria-hidden="true" />
            ) : (
                <Clock3 aria-hidden="true" />
            )}
            {status}
        </Badge>
    );
}

export function attentionDescription(entry: DashboardAttentionEntry) {
    return entry.delay_days > 0
        ? `${entry.delay_days} business ${entry.delay_days === 1 ? "day" : "days"} past the workflow target.`
        : `No movement for ${entry.idle_days} business ${entry.idle_days === 1 ? "day" : "days"}.`;
}

export default function DocumentDetail({
    document,
    attention,
    viewer,
    canProcess,
    inOverview = false,
    onClose,
}: {
    document: DashboardDocument;
    attention?: DashboardAttentionEntry;
    viewer: boolean;
    canProcess: boolean;
    inOverview?: boolean;
    onClose?: () => void;
}) {
    const { steps, summary, terminal } = documentRoute(document);
    const nextAction =
        !viewer && canProcess && !terminal ? document.next_action : null;
    const created = new Date(document.created_at);

    return (
        <div className="op-record-detail">
            <div className="op-detail-top">
                <span>{categoryLabels[document.category]}</span>
                <DocumentStatus status={document.status} />
            </div>
            <h3>{document.reference_number}</h3>
            <p className="op-detail-purpose">{document.purpose}</p>
            <dl className="op-detail-facts">
                <div>
                    <dt>Procurement</dt>
                    <dd>
                        <Link
                            href={route(
                                "procurements.show",
                                document.procurement_id,
                            )}
                        >
                            #{document.procurement_id}
                        </Link>
                    </dd>
                </div>
                <div>
                    <dt>Current office</dt>
                    <dd>{document.current_office_name ?? "Not assigned"}</dd>
                </div>
                <div>
                    <dt>Created</dt>
                    <dd>
                        {Number.isNaN(created.getTime())
                            ? "Unavailable"
                            : new Intl.DateTimeFormat("en-PH", {
                                  day: "2-digit",
                                  month: "short",
                                  year: "numeric",
                              }).format(created)}
                    </dd>
                </div>
            </dl>
            <DocumentActivity actions={document.recent_actions} />
            {attention && (
                <div className="op-detail-warning">
                    <AlertTriangle aria-hidden="true" />
                    <div>
                        <strong>Needs attention</strong>
                        <p>
                            {attentionDescription(attention)}{" "}
                            {attention.awaiting_receipt
                                ? document.current_substep_id ? `Awaiting receipt; the parent deadline remains ${document.parent_eta ?? "unchanged"}.` : "Awaiting receipt; the workflow target has not started."
                                : attention.expected_days != null
                                  ? `Held ${attention.days_at_current_step} business days against a ${attention.expected_days}-day target.`
                                  : ""}
                        </p>
                    </div>
                </div>
            )}
            {document.current_substep_id && <p className="text-sm text-muted-foreground">Substep due {document.substep_eta} · Parent due {document.parent_eta}</p>}
            <div className="op-timeline-title">
                <h4>Document route</h4>
                <span>{summary}</span>
            </div>
            <DocumentRouteSteps steps={steps} variant="dashboard" />
            {steps.length === 0 && (
                <p className="op-inline-empty">
                    No workflow is assigned to this document.
                </p>
            )}
            {inOverview ? (
                <Button
                    data-slot="button"
                    className="op-detail-button"
                    onClick={onClose}
                    disabled={!onClose}
                >
                    Close overview
                    <ArrowUpRight aria-hidden="true" />
                </Button>
            ) : document.url ? (
                <Button data-slot="button" asChild className="op-detail-button">
                    <Link href={document.url}>
                        View document
                        <ArrowUpRight aria-hidden="true" />
                    </Link>
                </Button>
            ) : (
                <p className="op-inline-empty">
                    Document details are unavailable.
                </p>
            )}
            {nextAction && (
                <div className="op-next-action">
                    <strong>Next action</strong>
                    <Button data-slot="button" asChild>
                        <Link href={nextAction.url}>{nextAction.label}</Link>
                    </Button>
                    <p>
                        Processing opens on the transaction page. Office
                        eligibility is checked before any action.
                    </p>
                </div>
            )}
            {viewer && (
                <p className="op-read-only">
                    <ShieldCheck aria-hidden="true" />
                    You have view-only access
                </p>
            )}
            {inOverview && document.url && (
                <Button
                    data-slot="button"
                    asChild
                    variant="link"
                    className="op-document-page-link"
                >
                    <Link href={document.url}>
                        Open document page
                        <ArrowUpRight aria-hidden="true" />
                    </Link>
                </Button>
            )}
        </div>
    );
}
