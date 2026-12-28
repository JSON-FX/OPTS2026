<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Procurement;

class ProcurementBusinessRules
{
    /**
     * Check if a Purchase Request can be created for the procurement.
     * Returns true if no PR exists, false if PR already exists.
     */
    public function canCreatePR(Procurement $procurement): bool
    {
        return ! $procurement->purchaseRequest()->exists();
    }

    public function canCreatePO(Procurement $procurement): bool
    {
        return $this->purchaseOrderCreationError($procurement) === null;
    }

    public function purchaseOrderCreationError(Procurement $procurement): ?string
    {
        return match (true) {
            $procurement->epa_status === 'held' => 'BAC Secretariat must release the EPA award restriction first.',
            $procurement->purchaseOrder()->exists() => 'This procurement already has a purchase order.',
            ! $procurement->purchaseRequest()->where('transactions.status', 'Completed')->exists() => 'Complete the purchase request before creating a purchase order.',
            default => null,
        };
    }

    public function canCreateVCH(Procurement $procurement): bool
    {
        return $this->voucherCreationError($procurement) === null;
    }

    public function voucherCreationError(Procurement $procurement): ?string
    {
        return match (true) {
            $procurement->epa_status === 'held' => 'BAC Secretariat must release the EPA award restriction first.',
            $procurement->voucher()->exists() => 'This procurement already has a voucher.',
            ! $procurement->purchaseOrder()->where('transactions.status', 'Completed')->exists() => 'Complete the purchase order before creating a voucher.',
            default => null,
        };
    }

    /**
     * Check if a Purchase Request can be deleted.
     * Returns true only if no PO exists (prevents orphaned dependencies).
     */
    public function canDeletePR(Procurement $procurement): bool
    {
        return $procurement->epa_status !== 'held' && ! $procurement->purchaseOrder()->exists();
    }

    /**
     * Check if a Purchase Order can be deleted.
     * Returns true only if no VCH exists (prevents orphaned dependencies).
     */
    public function canDeletePO(Procurement $procurement): bool
    {
        return ! $procurement->voucher()->exists();
    }
}
