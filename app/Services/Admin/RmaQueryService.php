<?php

namespace App\Services\Admin;

use App\Models\Document;
use App\Models\ProductHandoverEvidence;
use App\Models\ProductWarrantyRule;
use App\Models\RepairOrder;
use App\Models\RepairRequest;
use App\Models\WarrantyAssessment;
use App\Repositories\Contracts\RmaQueryRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class RmaQueryService
{
    public function __construct(private readonly RmaQueryRepositoryInterface $queries, private readonly RmaCommandService $actors) {}

    /** @param array<string, mixed> $filters
     * @return LengthAwarePaginator<int, covariant Model>
     */
    public function search(string $kind, array $filters): LengthAwarePaginator
    {
        $context = (string) ($filters['context'] ?? '');
        $read = in_array($kind, ['cases', 'orders'], true) || in_array($context, ['rule_read', 'handover_history'], true);
        $permission = $kind === 'cases' ? 'repair-requests.view'
            : ($context === 'case_open' ? 'repair-requests.create'
                : ($read ? 'repair-orders.view' : 'repair-orders.warranty'));
        // Mandatory actor eligibility happens outside Gate::before, including for super-admin.
        $actor = $this->actors->actor($permission);
        $gate = Gate::forUser($actor);

        if ($kind === 'cases') {
            $gate->authorize('viewAny', RepairRequest::class);
        } elseif ($kind === 'orders') {
            $gate->authorize('viewAny', RepairOrder::class);
        } elseif ($kind === 'items') {
            $gate->authorize($context === 'rule_publish' ? 'create' : 'viewAny', ProductWarrantyRule::class);
        } elseif ($context === 'case_open') {
            $gate->authorize('create', RepairRequest::class);
            if ($kind === 'serials') {
                $this->queries->customer((int) $filters['customer_id']);
            }
        } else {
            $gate->authorize('viewAny', Document::class);
            if ($kind === 'documents' && in_array($context, ['assessment', 'override'], true)) {
                // Deny insufficient grants before looking up any client-supplied target identity.
                $gate->authorize('repair-requests.view');
                $gate->authorize('repair-orders.view');
                if ($context === 'override') {
                    $gate->authorize('repair-orders.warranty-override');
                }
                $order = $this->queries->order((int) $filters['order_id']);
                $gate->authorize($context === 'override' ? 'override' : 'create', [WarrantyAssessment::class, $order]);
            } else {
                $gate->authorize($context === 'handover_history' ? 'viewAny' : 'create', ProductHandoverEvidence::class);
                if (in_array($kind, ['documents', 'corrections'], true)) {
                    $serial = $this->queries->serial((int) $filters['serial_id']);
                    $gate->authorize('create', [ProductHandoverEvidence::class, $serial]);
                    if ($kind === 'documents' && $context === 'handover_correct') {
                        $gate->authorize('correct', $this->queries->evidence((int) $filters['evidence_id'], $serial->id));
                    }
                }
            }
        }

        $page = $this->queries->search($kind, $filters);
        // Current Policies admit all records after the gates above. Retain record-specific checks.
        foreach ($page->items() as $record) {
            if ($kind === 'documents') {
                $gate->authorize('view', $record);
            } elseif ($kind === 'corrections') {
                $gate->authorize('correct', $record);
            } elseif (in_array($kind, ['cases', 'orders'], true)) {
                $gate->authorize('view', $record);
            }
        }

        return $page;
    }
}
