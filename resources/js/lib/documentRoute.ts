import type { DashboardDocument } from "@/types/dashboard";

export function documentRoute(document: DashboardDocument) {
    const steps = [...document.workflow_steps].sort(
        (a, b) => a.step_order - b.step_order,
    );
    const current = steps.find((step) => step.id === document.current_step_id);
    const complete = document.status === "Completed";
    const cancelled = document.status === "Cancelled";
    const terminal = complete || cancelled;
    const pending =
        document.status === "In Progress" &&
        !document.received_at &&
        document.current_office_id != null;

    // Endorsement changes custody. Only receipt advances the workflow step.
    // Check the immediate target, since one office can appear several times.
    let active = current;
    if (pending && current) {
        const child = current.substeps?.find(
            (step) => step.id === document.current_substep_id,
        );
        const sibling = child && current.substeps?.find(
            (step) => step.step_order === child.step_order + 1,
        );
        const next = steps.find((step) => step.step_order === current.step_order + 1);
        const target = sibling ?? next?.substeps?.[0];
        const office = target ? target.office?.id : next?.office_id;
        active = office === document.current_office_id
            ? (sibling ? current : next)
            : undefined;
    }

    function summary() {
        if (!steps.length) return "No assigned route";
        if (cancelled) return "Route closed";
        if (complete) return `${steps.length}/${steps.length} complete`;
        if (!active) return pending ? "Awaiting receipt" : "Current step unavailable";
        const position = `Step ${active.step_order} of ${steps.length}`;
        return pending ? `${position} · Awaiting receipt` : position;
    }

    return {
        terminal,
        summary: summary(),
        steps: steps.map((step) => {
            const done = complete || (!!current && step.step_order < current.step_order);
            const isCurrent = !terminal && step === active;
            let label = "Upcoming office";
            if (cancelled) label = "Route closed";
            else if (done) label = "Step completed";
            else if (pending && step === current) {
                label = `Endorsed · awaiting receipt at ${document.current_office_name ?? "the receiving office"}`;
            } else if (pending && isCurrent) label = "Awaiting receipt";
            else if (isCurrent) {
                label = document.current_substep_id || step.office_id !== document.current_office_id
                    ? "Main step active"
                    : "Current office";
            }
            return { ...step, done, isCurrent, label };
        }),
    };
}
