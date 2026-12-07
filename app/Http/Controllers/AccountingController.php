<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountGroup;
use App\Models\Party;
use App\Models\Voucher;
use App\Services\AccountingService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AccountingController extends Controller
{
    public function __construct(private AccountingService $acc) {}

    private function date(Request $r, string $key, string $default): string
    {
        return $r->validate([$key => 'nullable|date_format:Y-m-d'])[$key] ?? $default;
    }

    // ---- groups ----
    public function groups()
    {
        return ['data' => AccountGroup::with('parent:id,name')->withCount('accounts')->orderBy('code')->get()];
    }

    public function saveGroup(Request $r, ?AccountGroup $group = null)
    {
        $data = $r->validate([
            'code' => ['required', 'string', 'max:40', Rule::unique('account_groups', 'code')->ignore($group?->id)],
            'name' => 'required|string|max:150',
            'parent_id' => 'nullable|exists:account_groups,id',
            'nature' => 'required|in:asset,liability,equity,income,expense',
        ]);
        if ($group && $group->system_key) {
            unset($data['nature']); // system groups keep their meaning
        }
        abort_if($group && ($data['parent_id'] ?? null) == $group->id, 422, 'A group cannot be its own parent.');
        $group ? $group->update($data) : $group = AccountGroup::create($data);
        Audit::log('account_group.save', $group->name);

        return response()->json($group, $group->wasRecentlyCreated ? 201 : 200);
    }

    public function deleteGroup(AccountGroup $group)
    {
        abort_if($group->system_key, 422, 'System groups cannot be deleted.');
        abort_if($group->accounts()->exists() || $group->children()->exists(), 422, 'This group still has accounts or sub-groups.');
        $group->delete();
        Audit::log('account_group.delete', $group->name);

        return response()->noContent();
    }

    // ---- accounts ----
    public function accounts(Request $r)
    {
        $q = Account::with('group:id,name,nature,system_key')->orderBy('name');
        if ($s = $r->query('search')) {
            $q->where('name', 'like', '%'.addcslashes($s, '%_\\').'%');
        }
        if ($g = $r->query('group_id')) {
            $q->where('group_id', (int) $g);
        }
        if ($r->boolean('active')) {
            $q->where('is_active', true);
        }

        return $r->boolean('all') ? $q->get() : $q->paginate($this->perPage($r));
    }

    public function saveAccount(Request $r, ?Account $account = null)
    {
        $data = $r->validate([
            'group_id' => 'required|exists:account_groups,id',
            'name' => ['required', 'string', 'max:150', Rule::unique('accounts', 'name')->ignore($account?->id)],
            'mobile' => 'nullable|string|max:40', 'email' => 'nullable|email|max:150', 'address' => 'nullable|string|max:250',
            'is_active' => 'sometimes|boolean',
        ]);
        abort_if($account && Party::where('account_id', $account->id)->exists(), 422, 'Edit this account from the customer/supplier screen.');
        $account ? $account->update($data) : $account = Account::create($data);
        Audit::log('account.save', $account->name);

        return response()->json($account, $account->wasRecentlyCreated ? 201 : 200);
    }

    public function deleteAccount(Account $account)
    {
        abort_if($account->lines()->exists() || Party::where('account_id', $account->id)->exists(), 422, 'This account has transactions or belongs to a customer/supplier; deactivate it instead.');
        $account->delete();
        Audit::log('account.delete', $account->name);

        return response()->noContent();
    }

    // ---- vouchers ----
    public function vouchers(Request $r)
    {
        $q = Voucher::query()->withSum('lines as amount', 'debit')->orderByDesc('date')->orderByDesc('id');
        if ($t = $r->query('type')) {
            $q->where('type', $t);
        }
        if ($f = $r->query('from')) {
            $q->where('date', '>=', $f);
        }
        if ($to = $r->query('to')) {
            $q->where('date', '<=', $to);
        }
        if ($s = $r->query('search')) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('voucher_no', 'like', $like)->orWhere('narration', 'like', $like));
        }

        return $q->paginate($this->perPage($r));
    }

    public function voucher(Voucher $voucher)
    {
        return $voucher->load('lines.account:id,name');
    }

    public function storeVoucher(Request $r)
    {
        $d = $r->validate([
            'type' => 'required|in:CR,CP,JV',
            'date' => 'required|date_format:Y-m-d',
            'narration' => 'nullable|string|max:500', 'reference' => 'nullable|string|max:80',
            // CR/CP: one cash/bank account plus the counter accounts. JV: free lines.
            'cash_account_id' => 'required_unless:type,JV|nullable|exists:accounts,id',
            'lines' => 'required|array|min:1|max:100',
            'lines.*.account_id' => 'required|exists:accounts,id',
            'lines.*.amount' => 'required_unless:type,JV|nullable|numeric|gt:0|max:999999999',
            'lines.*.debit' => 'nullable|numeric|min:0|max:999999999', 'lines.*.credit' => 'nullable|numeric|min:0|max:999999999',
            'lines.*.memo' => 'nullable|string|max:250',
        ]);
        if ($d['type'] === 'JV') {
            $lines = $d['lines'];
        } else {
            $cashIds = Account::whereHas('group', fn ($g) => $g->whereIn('system_key', ['cash', 'bank']))->pluck('id')->all();
            abort_unless(in_array((int) $d['cash_account_id'], $cashIds, true), 422, 'The cash/bank account must belong to a Cash or Bank group.');
            $total = 0;
            $lines = [];
            foreach ($d['lines'] as $l) {
                $amt = (float) $l['amount'];
                $total += $amt;
                // Receipt: money in (debit cash), counter account credited. Payment is the reverse.
                $lines[] = ['account_id' => $l['account_id'], 'memo' => $l['memo'] ?? null] + ($d['type'] === 'CR' ? ['credit' => $amt] : ['debit' => $amt]);
            }
            $lines[] = ['account_id' => $d['cash_account_id']] + ($d['type'] === 'CR' ? ['debit' => round($total, 2)] : ['credit' => round($total, 2)]);
        }
        $v = $this->acc->post($d['type'], $d['date'], $lines, $d['narration'] ?? null, $d['reference'] ?? null, $r->user()->id);

        return response()->json($v, 201);
    }

    public function voidVoucher(Request $r, Voucher $voucher)
    {
        return $this->acc->void($voucher, $r->user()->id);
    }

    // ---- reports ----
    public function ledger(Request $r)
    {
        $r->validate(['account_id' => 'required|exists:accounts,id']);
        $from = $this->date($r, 'from', now()->startOfYear()->toDateString());
        $to = $this->date($r, 'to', now()->toDateString());

        return ['account' => Account::with('group:id,name')->find($r->query('account_id'))] + $this->acc->ledger((int) $r->query('account_id'), $from, $to);
    }

    public function trialBalance(Request $r)
    {
        return $this->acc->trialBalance($this->date($r, 'as_on', now()->toDateString()));
    }

    public function balanceSheet(Request $r)
    {
        return $this->acc->balanceSheet($this->date($r, 'as_on', now()->toDateString()));
    }

    public function profitLoss(Request $r)
    {
        return $this->acc->profitLoss($this->date($r, 'from', now()->startOfYear()->toDateString()), $this->date($r, 'to', now()->toDateString()));
    }

    public function outstanding(Request $r, string $kind)
    {
        return $this->acc->partyBalances($kind === 'customer' ? 'receivable' : 'payable', $this->date($r, 'as_on', now()->toDateString()));
    }

    // ---- customers & suppliers ----
    public function parties(Request $r)
    {
        $r->validate(['kind' => 'required|in:customer,supplier']);
        $q = Party::with('customerType:id,name')->where('kind', $r->query('kind'))->orderBy('name');
        if ($s = $r->query('search')) {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('mobile', 'like', $like)->orWhere('code', 'like', $like));
        }

        return $r->boolean('all') ? $q->get() : $q->paginate($this->perPage($r));
    }

    public function saveParty(Request $r, ?Party $party = null)
    {
        $kind = $party?->kind ?? $r->input('kind');
        abort_unless(in_array($kind, ['customer', 'supplier'], true), 422, 'kind must be customer or supplier.');
        $data = $r->validate([
            'code' => ['nullable', 'string', 'max:40', Rule::unique('parties', 'code')->where('kind', $kind)->ignore($party?->id)],
            'name' => ['required', 'string', 'max:150', Rule::unique('accounts', 'name')->ignore($party?->account_id)],
            'customer_type_id' => 'nullable|exists:customer_types,id',
            'contact_person' => 'nullable|string|max:120', 'mobile' => 'nullable|string|max:40', 'email' => 'nullable|email|max:150',
            'address' => 'nullable|string', 'shipping_address' => 'nullable|string', 'nid' => 'nullable|string|max:40',
            'vat_reg_no' => 'nullable|string|max:60', 'tin_no' => 'nullable|string|max:60', 'trade_license' => 'nullable|string|max:60',
            'discount_rate' => 'nullable|numeric|min:0|max:100', 'credit_limit' => 'nullable|numeric|min:0|max:999999999',
            'is_active' => 'sometimes|boolean',
        ]);

        return DB::transaction(function () use ($data, $party, $kind) {
            $account = ['name' => $data['name'], 'mobile' => $data['mobile'] ?? null, 'email' => $data['email'] ?? null, 'address' => $data['address'] ?? null, 'is_active' => $data['is_active'] ?? true];
            if ($party) {
                $party->account->update($account);
                $party->update($data);
            } else {
                $group = AccountGroup::where('system_key', $kind === 'customer' ? 'receivable' : 'payable')->firstOrFail();
                $acct = Account::create($account + ['group_id' => $group->id]);
                $party = Party::create($data + ['kind' => $kind, 'account_id' => $acct->id]);
            }
            Audit::log("$kind.save", $party->name);

            return response()->json($party->load('customerType:id,name'), $party->wasRecentlyCreated ? 201 : 200);
        });
    }

    public function deleteParty(Party $party)
    {
        abort_if($party->account->lines()->exists(), 422, 'This party has transactions; deactivate it instead.');
        DB::transaction(function () use ($party) {
            $account = $party->account;
            $party->delete();
            $account->delete();
        });
        Audit::log("{$party->kind}.delete", $party->name);

        return response()->noContent();
    }
}
