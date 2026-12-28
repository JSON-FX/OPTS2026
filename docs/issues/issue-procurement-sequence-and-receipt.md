# Procurement sequence and pending receipts

## Report

Local OPTS testing reproduced both problems. Procurement 10 accepted a PO and a voucher before their predecessors finished. In procurement 11 the voucher overview named the Mayor’s Office as current while its route still called Budget current. These were reported in the local acceptance session, with no external issue.

| Measure | Assessment | Evidence |
| --- | --- | --- |
| Severity | High | Early creation lets an office finish a voucher while the PR and PO remain open. The conflicting office labels also obscure who must receive it. |
| Complexity | Moderate | Two shared rules protect both forms and saves. Two React views interpret the same route. |
| Confidence | High | Both problems reproduced in the UI and match the code paths below. |

## Reproduction and causes

1. Create a PR, leave it open and view the procurement. The PO button becomes available. Repeat with an open PO for the voucher. The buttons read the permissions returned at `ProcurementController.php:205–207`.
2. The form, the initial submission and the locked submission all use the same check in `PurchaseOrderController.php:41,83,95` and `VoucherController.php:41,82,91`. The original rules in `ProcurementBusinessRules.php:24–39` check only `purchaseRequest()->exists()` or `purchaseOrder()->exists()`. The restriction added in a7fe00f covers held awards only. Document completion lives on the linked transaction.
3. Endorse a document and open the procurement’s document overview before receipt. `EndorsementService.php:90–94` sets the destination office and clears receipt. The step advances only on receipt at lines 276–279 and 388–403.
4. `DashboardService.php:315–347` supplies separate office, receipt and step fields. `ProcurementWorkspace.tsx:2390–2448` used the office in the heading but only the step ID for the route. That split arrived in a7fe00f. The dashboard already distinguished most pending transfers.

## Fix and checks

Require a live, completed predecessor for each new document in the shared service. Keep duplicate checks, held award restrictions and the locked check before numbering. Use consistent reasons in the controllers, validation rules and workspace. Preserve existing records and permissions.

Share the dashboard and procurement route interpretation. Distinguish a pending handoff from a completed step. Handle repeated offices, substeps, off-route destinations and closed routes without changing workflow advancement or timers.

Cover early form access, submissions, all non-completed statuses, holds, soft deletion and valid creation. Update fixtures that assumed an open predecessor qualified. Run PHPUnit on SQLite, the MySQL concurrency cases in isolation, the frontend unit tests, Pint, `npm run build` and `git diff --check`. Then rerun the four-office workflow through ego lite with one fresh local procurement. Verify the pending and received views, all five transfers and the order of the three completions.
