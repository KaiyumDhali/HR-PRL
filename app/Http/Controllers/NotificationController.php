<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Alerts worked out on demand from live data, so they can never be stale or pile up. */
class NotificationController extends Controller
{
    public function index(Request $r)
    {
        $role = $r->user()->role;
        $today = now()->toDateString();
        $items = [];
        $add = function (string $title, int $count, string $link, string $level = 'info') use (&$items) {
            if ($count > 0) {
                $items[] = ['title' => $title, 'count' => $count, 'link' => $link, 'level' => $level];
            }
        };
        $n = fn (string $table, array $where, ?callable $more = null) => (int) tap(DB::table($table)->where($where), fn ($q) => $more && $more($q))->count();

        if (in_array($role, ['admin', 'hr'], true)) {
            $add('Leave requests waiting', $n('leave_requests', ['status' => 'pending']), '/leaves');
            $add('Attendance requests waiting', $n('attendance_requests', ['status' => 'pending']), '/attendance-requests');
        }
        if ($role === 'admin') {
            $add('Production batches waiting for approval', $n('production_batches', ['status' => 'requested']), '/batches');
            $add('Sales orders waiting for approval', $n('sales_orders', ['status' => 'pending']), '/sales-orders');
        }
        if (in_array($role, ['admin', 'accountant'], true)) {
            $add('Approved sales orders not yet invoiced', $n('sales_orders', ['status' => 'approved']), '/sales-orders');
            $add('Overdue service visits', $n('service_visits', ['status' => 'pending'], fn ($q) => $q->where('due_date', '<', $today)), '/services', 'warning');
            $add('Overdue lift jobs', $n('lift_jobs', ['status' => 'scheduled'], fn ($q) => $q->where('scheduled_date', '<', $today)), '/lift-jobs', 'warning');
            $add('Lift contracts ending within 30 days', $n('lift_contracts', ['status' => 'active'], fn ($q) => $q->whereBetween('end_date', [$today, now()->addDays(30)->toDateString()])), '/lift-contracts');
            $add('Completed lift jobs not yet billed', $n('lift_jobs', ['status' => 'completed', 'is_billable' => true], fn ($q) => $q->whereNull('bill_id')), '/lift-jobs');
            $add('Unpaid lift bills', $n('lift_bills', [], fn ($q) => $q->whereIn('status', ['unpaid', 'partial'])), '/lift-bills');
            $add('Products at or below reorder level', Product::where('is_active', true)->where('reorder_level', '>', 0)->whereColumn('stock_qty', '<=', 'reorder_level')->count(), '/stock', 'warning');
        }

        return ['total' => array_sum(array_column($items, 'count')), 'items' => $items];
    }
}
