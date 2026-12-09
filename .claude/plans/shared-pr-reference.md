# Shared PR reference numbers

Both the direct purchase request controller and the Planning integration allocate references in the OPTS transaction that saves the PR. Keep the existing per-year PR sequence and the unique index on transactions.reference_number. Resolve the fund from the chosen fund type and the requesting office from the procurement end user or verified Planning office.

- Emit PR-{fund abbreviation}-{requesting office abbreviation}-{year}-{month}-{sequence}, including for new continuation PRs. Preserve continuation status on the transaction.
- Keep new manually entered PR numbers within the same format and annual numbering rules. Preserve historical references and Planning receipt retries exactly.
- Widen the indexed reference and the Planning receipt validator to accommodate both codes. Keep PO and voucher numbering intact.
- Update create-form estimates and test both entry paths, mixed concurrent creations, rollback, legacy references, and exact receipt replay in isolated databases. Verify the local development deployment without creating shared test records.

## Approved extension

Include the original requesting office in purchase orders and vouchers. Use PO-{office}-YYYY-MM-NNN, CONT-PO-{office}-YYYY-MM-NNN for continuation POs, and VCH-{office}-YYYY-MM-NNN. Retain separate PO and voucher counters per year. Apply the rules to newly issued references, preserve already issued numbers on unrelated edits, and test both legacy and new numbering. Use the same widened indexed column.
