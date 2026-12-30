<?php

namespace App\Http\Controllers;

use App\ShippingLine;
use App\Models\ShippingLineAlias;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

/**
 * Manages the shipping line lookup used by the purchase form. Lines are added
 * inline from that form, so this only needs to create and list them.
 */
class ShippingLineController extends Controller
{
    /**
     * Stores a shipping line and returns it for the select to pick up.
     */
    public function store(Request $request)
    {
        if (! auth()->user()->can('purchase.create') && ! auth()->user()->can('purchase.update')) {
            abort(403, 'Unauthorized action.');
        }

        $request->validate(['name' => 'required|string|max:191']);

        $business_id = $request->session()->get('user.business_id');
        $name = trim($request->input('name'));

        try {
            $normalized = ShippingLineAlias::normalize($name);
            $alias = ShippingLineAlias::where('business_id', $business_id)->where('normalized_alias', $normalized)->first();
            $shipping_line = $alias ? ShippingLine::where('business_id', $business_id)->find($alias->shipping_line_id) : null;
            if (! $shipping_line) {
                $shipping_line = ShippingLine::where('business_id', $business_id)->get()->first(function ($line) use ($normalized) {
                    return ShippingLineAlias::normalize($line->name) === $normalized;
                });
            }

            if (empty($shipping_line)) {
                $shipping_line = ShippingLine::create([
                    'business_id' => $business_id,
                    'name' => $name,
                    'created_by' => $request->session()->get('user.id'),
                ]);
            }

            ShippingLineAlias::firstOrCreate([
                'business_id' => $business_id,
                'normalized_alias' => $normalized,
            ], [
                'shipping_line_id' => $shipping_line->id,
                'alias' => $name,
                'created_by' => $request->session()->get('user.id'),
            ]);
            (new \Modules\Accounting\Utils\AccountingLedgerResolver())->carrier($business_id, $shipping_line->id);

            $output = [
                'success' => true,
                'id' => $shipping_line->id,
                'name' => $shipping_line->name,
                'msg' => __('lang_v1.added_success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = [
                'success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return $output;
    }

    public function masterIndex(Request $request)
    {
        $this->authorizeMaster($request);
        $businessId = $request->session()->get('user.business_id');
        $shippingLines = ShippingLine::where('business_id', $businessId)->with('aliases')->orderBy('name')->get();
        return view('purchase.shipping_line_master', compact('shippingLines'));
    }

    public function masterStore(Request $request)
    {
        $this->authorizeMaster($request);
        $data = $request->validate(['name' => 'required|string|max:191']);
        $businessId = $request->session()->get('user.business_id');
        $name = trim($data['name']);
        $normalized = ShippingLineAlias::normalize($name);
        $existingAlias = ShippingLineAlias::where('business_id', $businessId)->where('normalized_alias', $normalized)->first();
        if ($existingAlias) {
            return back()->withErrors(['name' => 'That name is already registered as '.$existingAlias->shippingLine->name.'.']);
        }
        $line = ShippingLine::create(['business_id' => $businessId, 'name' => $name, 'created_by' => $request->session()->get('user.id')]);
        ShippingLineAlias::create(['business_id' => $businessId, 'shipping_line_id' => $line->id, 'alias' => $name, 'normalized_alias' => $normalized, 'created_by' => $request->session()->get('user.id')]);
        (new \Modules\Accounting\Utils\AccountingLedgerResolver())->carrier($businessId, $line->id);
        return back()->with('status', ['success' => 1, 'msg' => 'Shipping company added.']);
    }

    public function addAlias(Request $request, $id)
    {
        $this->authorizeMaster($request);
        $data = $request->validate(['alias' => 'required|string|max:191']);
        $businessId = $request->session()->get('user.business_id');
        $line = ShippingLine::where('business_id', $businessId)->findOrFail($id);
        $alias = trim($data['alias']);
        $normalized = ShippingLineAlias::normalize($alias);
        $existing = ShippingLineAlias::where('business_id', $businessId)->where('normalized_alias', $normalized)->first();
        if ($existing && (int) $existing->shipping_line_id !== (int) $line->id) {
            return back()->withErrors(['alias' => 'This alias belongs to '.$existing->shippingLine->name.'. Merge or rename that company first.']);
        }
        ShippingLineAlias::firstOrCreate(['business_id' => $businessId, 'normalized_alias' => $normalized], [
            'shipping_line_id' => $line->id, 'alias' => $alias, 'created_by' => $request->session()->get('user.id'),
        ]);
        return back()->with('status', ['success' => 1, 'msg' => 'Shipping company alias saved.']);
    }

    public function merge(Request $request, $targetId)
    {
        $this->authorizeMaster($request);
        $businessId = $request->session()->get('user.business_id');
        $data = $request->validate(['source_id' => 'required|integer']);
        $target = ShippingLine::where('business_id', $businessId)->findOrFail($targetId);
        $source = ShippingLine::where('business_id', $businessId)->findOrFail($data['source_id']);
        abort_if((int) $target->id === (int) $source->id, 422, 'Choose two different shipping companies.');

        DB::transaction(function () use ($businessId, $target, $source, $request) {
            $targetLedger = (new \Modules\Accounting\Utils\AccountingLedgerResolver())->carrier($businessId, $target->id);
            DB::table('transactions')->where('business_id', $businessId)->where('shipping_line_id', $source->id)->update(['shipping_line_id' => $target->id]);
            DB::table('purchase_shipping_allocations')->whereIn('transaction_id', function ($query) use ($businessId) {
                $query->select('id')->from('transactions')->where('business_id', $businessId);
            })->where('shipping_line_id', $source->id)->update(['shipping_line_id' => $target->id]);
            DB::table('purchase_shipping_payments')->where('business_id', $businessId)->where('shipping_line_id', $source->id)->update(['shipping_line_id' => $target->id]);
            $transactions = DB::table('transactions')->where('business_id', $businessId)->whereNotNull('shipping_line_ids')->get(['id', 'shipping_line_ids']);
            foreach ($transactions as $transaction) {
                $ids = is_array($transaction->shipping_line_ids) ? $transaction->shipping_line_ids : json_decode($transaction->shipping_line_ids, true);
                if (! is_array($ids) || ! in_array((int) $source->id, array_map('intval', $ids), true)) {
                    continue;
                }
                $ids = array_values(array_unique(array_map(function ($id) use ($source, $target) {
                    return (int) $id === (int) $source->id ? (int) $target->id : (int) $id;
                }, $ids)));
                DB::table('transactions')->where('id', $transaction->id)->update(['shipping_line_ids' => json_encode($ids)]);
            }

            $oldAliases = ShippingLineAlias::where('business_id', $businessId)->where('shipping_line_id', $source->id)->get();
            $oldLedgerNames = $oldAliases->pluck('normalized_alias')->push(ShippingLineAlias::normalize($source->name))->unique()->all();
            ShippingLineAlias::firstOrCreate(['business_id' => $businessId, 'normalized_alias' => ShippingLineAlias::normalize($source->name)], [
                'shipping_line_id' => $target->id, 'alias' => $source->name, 'created_by' => $request->session()->get('user.id'),
            ]);
            foreach ($oldAliases as $alias) {
                ShippingLineAlias::where('id', $alias->id)->update(['shipping_line_id' => $target->id]);
            }

            $oldLedgers = \Modules\Accounting\Entities\AccountingAccount::where('business_id', $businessId)->get()
                ->filter(function ($account) use ($source, $oldLedgerNames) {
                    return ((string) $account->source_type === 'shipping_line' && (int) $account->source_id === (int) $source->id)
                        || in_array(ShippingLineAlias::normalize($account->name), $oldLedgerNames, true);
                })->where('id', '!=', $targetLedger->id);
            foreach ($oldLedgers as $oldLedger) {
                DB::table('accounting_accounts_transactions')->where('accounting_account_id', $oldLedger->id)->update([
                    'accounting_account_id' => $targetLedger->id,
                    'subledger_type' => 'shipping_line',
                    'subledger_id' => $target->id,
                ]);
                $oldLedger->status = 'inactive';
                $oldLedger->save();
            }
            $source->delete();
        });

        return redirect()->route('shipping-lines.master')->with('status', ['success' => 1, 'msg' => 'Shipping company merged into '.$target->name.'.']);
    }

    protected function authorizeMaster(Request $request)
    {
        abort_unless(auth()->user()->can('accounting.manage_accounts') || auth()->user()->can('purchase.update'), 403);
    }
}
