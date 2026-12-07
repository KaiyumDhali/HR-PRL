<?php

namespace App\Http\Controllers;

use App\Models\LiftBill;
use App\Models\LiftContract;
use App\Models\LiftJob;
use App\Models\LiftUnit;
use App\Services\LiftService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LiftController extends Controller
{
    public function __construct(private LiftService $svc) {}

    public function dashboard()
    {
        $today = now()->toDateString();
        $soon = now()->addDays(30)->toDateString();

        return [
            'units' => LiftUnit::where('is_active', true)->count(),
            'active_contracts' => LiftContract::where('status', 'active')->where('end_date', '>=', $today)->count(),
            'expiring' => LiftContract::where('status', 'active')->whereBetween('end_date', [$today, $soon])->count(),
            'overdue_jobs' => LiftJob::where('status', 'scheduled')->where('scheduled_date', '<', $today)->count(),
            'week_jobs' => LiftJob::where('status', 'scheduled')->whereBetween('scheduled_date', [$today, now()->addDays(7)->toDateString()])->count(),
            'unpaid_total' => round((float) LiftBill::whereIn('status', ['unpaid', 'partial'])->selectRaw('COALESCE(SUM(total_amount - paid_amount),0) as d')->value('d'), 2),
            'unbilled_jobs' => LiftJob::where('status', 'completed')->where('is_billable', true)->whereNull('bill_id')->count(),
        ];
    }

    // ---- units ----
    public function units(Request $r)
    {
        $q = LiftUnit::with('party:id,name')->orderBy('site_name');
        if ($s = $r->query('search')) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('site_name', 'like', $like)->orWhere('lift_code', 'like', $like));
        }
        if ($p = $r->query('party_id')) {
            $q->where('party_id', (int) $p);
        }

        return $r->boolean('all') ? $q->where('is_active', true)->get() : $q->paginate($this->perPage($r));
    }

    public function saveUnit(Request $r, ?LiftUnit $unit = null)
    {
        $d = $r->validate([
            'party_id' => 'required|exists:parties,id', 'lift_code' => ['nullable', 'string', 'max:50', Rule::unique('lift_units', 'lift_code')->ignore($unit?->id)], 'site_name' => 'required|string|max:150',
            'site_address' => 'nullable|string', 'brand' => 'nullable|string|max:100', 'model' => 'nullable|string|max:100', 'capacity_persons' => 'nullable|integer|min:0',
            'floors' => 'nullable|integer|min:0', 'installation_date' => 'nullable|date_format:Y-m-d', 'is_active' => 'sometimes|boolean', 'remarks' => 'nullable|string',
        ]);
        abort_unless(\App\Models\Party::where('id', $d['party_id'])->where('kind', 'customer')->exists(), 422, 'Choose a customer.');
        $unit ? $unit->update($d) : $unit = LiftUnit::create($d);

        return response()->json($unit, $unit->wasRecentlyCreated ? 201 : 200);
    }

    // ---- contracts ----
    public function contracts(Request $r)
    {
        return LiftContract::with('party:id,name')->withCount('units')->orderByDesc('start_date')->orderByDesc('id')->paginate($this->perPage($r));
    }

    public function contract(LiftContract $contract)
    {
        return $contract->load('party:id,name,mobile', 'units:id,lift_code,site_name', 'bills');
    }

    public function storeContract(Request $r)
    {
        $d = $r->validate([
            'party_id' => 'required|exists:parties,id', 'start_date' => 'required|date_format:Y-m-d', 'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
            'billing_cycle' => 'required|in:monthly,quarterly,half_yearly,yearly', 'fee_per_cycle' => 'required|numeric|gt:0|max:999999999', 'visits_per_year' => 'nullable|integer|min:0|max:52',
            'terms' => 'nullable|string', 'unit_ids' => 'required|array|min:1', 'unit_ids.*' => 'integer|exists:lift_units,id',
        ]);

        return response()->json($this->svc->createContract($d, $d['unit_ids'], $r->user()->id), 201);
    }

    public function billContract(Request $r, LiftContract $contract)
    {
        $d = $r->validate(['bill_date' => 'required|date_format:Y-m-d']);

        return response()->json($this->svc->billContract($contract, $d['bill_date'], $r->user()->id), 201);
    }

    public function cancelContract(LiftContract $contract)
    {
        return $this->svc->cancelContract($contract);
    }

    // ---- jobs ----
    public function jobs(Request $r)
    {
        $q = LiftJob::with('unit:id,lift_code,site_name', 'party:id,name')->orderBy('scheduled_date')->orderBy('id');
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }
        if ($r->boolean('overdue')) {
            $q->where('status', 'scheduled')->where('scheduled_date', '<', now()->toDateString());
        }
        if ($f = $r->query('from')) {
            $q->where('scheduled_date', '>=', $f);
        }
        if ($t = $r->query('to')) {
            $q->where('scheduled_date', '<=', $t);
        }

        return $q->paginate($this->perPage($r));
    }

    public function job(LiftJob $job)
    {
        return $job->load('unit', 'party:id,name', 'parts.product:id,code,name', 'bill:id,bill_no,status');
    }

    public function storeJob(Request $r)
    {
        $d = $r->validate([
            'lift_unit_id' => 'required|exists:lift_units,id', 'contract_id' => 'nullable|exists:lift_contracts,id', 'job_type' => 'required|in:amc_visit,repair,breakdown',
            'scheduled_date' => 'required|date_format:Y-m-d', 'technician_name' => 'nullable|string|max:100', 'technician_mobile' => 'nullable|string|max:20', 'problem' => 'nullable|string',
        ]);

        return response()->json($this->svc->createJob($d, $r->user()->id), 201);
    }

    public function completeJob(Request $r, LiftJob $job)
    {
        $d = $r->validate([
            'completed_date' => 'required|date_format:Y-m-d', 'work_done' => 'nullable|string', 'technician_name' => 'nullable|string|max:100', 'technician_mobile' => 'nullable|string|max:20',
            'is_billable' => 'sometimes|boolean', 'service_charge' => 'nullable|numeric|min:0|max:999999999',
            'parts' => 'nullable|array|max:100', 'parts.*.product_id' => 'required|exists:products,id', 'parts.*.warehouse_id' => 'required|exists:warehouses,id',
            'parts.*.quantity' => 'required|numeric|gt:0|max:999999999', 'parts.*.unit_price' => 'nullable|numeric|min:0|max:999999999',
        ]);

        return $this->svc->completeJob($job, $d, $d['parts'] ?? [], $r->user()->id);
    }

    public function cancelJob(LiftJob $job)
    {
        return $this->svc->cancelJob($job);
    }

    public function billJob(Request $r, LiftJob $job)
    {
        $d = $r->validate(['bill_date' => 'required|date_format:Y-m-d', 'discount' => 'nullable|numeric|min:0']);

        return response()->json($this->svc->billJob($job, $d['bill_date'], (float) ($d['discount'] ?? 0), $r->user()->id), 201);
    }

    // ---- bills ----
    public function bills(Request $r)
    {
        $q = LiftBill::with('party:id,name')->orderByDesc('bill_date')->orderByDesc('id');
        if ($s = $r->query('status')) {
            $q->where('status', $s);
        }

        return $q->paginate($this->perPage($r));
    }

    public function bill(LiftBill $bill)
    {
        return $bill->load('party:id,name,mobile,address', 'payments', 'contract:id,contract_no');
    }

    public function payBill(Request $r, LiftBill $bill)
    {
        $d = $r->validate(['amount' => 'required|numeric|gt:0|max:999999999', 'cash_account_id' => 'required|exists:accounts,id', 'date' => 'required|date_format:Y-m-d', 'remarks' => 'nullable|string|max:250']);

        return response()->json($this->svc->pay($bill, (float) $d['amount'], $d['cash_account_id'], $d['date'], $d['remarks'] ?? null, $r->user()->id), 201);
    }

    public function cancelBill(Request $r, LiftBill $bill)
    {
        return $this->svc->cancelBill($bill, $r->user()->id);
    }
}
