import SubworkflowDetails from "@/Components/SubworkflowDetails";
import type { documentRoute } from "@/lib/documentRoute";
import { Check } from "lucide-react";

export default function DocumentRouteSteps({
    steps,
    variant,
}: {
    steps: ReturnType<typeof documentRoute>["steps"];
    variant: "dashboard" | "procurement";
}) {
    const dashboard = variant === "dashboard";
    const doneClass = dashboard ? "is-complete" : "is-done";

    return (
        <ol className={dashboard ? "op-route" : undefined}>
            {steps.map((step) => (
                <li
                    key={step.id}
                    className={step.done ? doneClass : step.isCurrent ? "is-current" : ""}
                >
                    <span className={dashboard ? "op-route-dot" : undefined}>
                        {step.done ? <Check aria-hidden="true" /> : step.step_order}
                    </span>
                    <div>
                        <strong>{step.office_name}</strong>
                        <small>{step.label}</small>
                        <SubworkflowDetails substeps={step.substeps} />
                    </div>
                </li>
            ))}
        </ol>
    );
}
