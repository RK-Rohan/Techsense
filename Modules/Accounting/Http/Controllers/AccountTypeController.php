<?php

namespace Modules\Accounting\Http\Controllers;

use App\Business;
use App\Utils\ModuleUtil;
use DB;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Entities\AccountingAccountType;
use Yajra\DataTables\Facades\DataTables;

class AccountTypeController extends Controller
{
    protected $accountingUtil;

    /**
     * Constructor
     *
     * @return void
     */
    public function __construct(ModuleUtil $moduleUtil)
    {
        $this->moduleUtil = $moduleUtil;
    }

    protected function authorizeAccountTypeManagement($business_id)
    {
        if (auth()->user()->can('superadmin')) {
            return;
        }

        if (! $this->moduleUtil->hasThePermissionInSubscription($business_id, 'accounting_module')
            || ! auth()->user()->can('accounting.manage_accounts')) {
            abort(403, 'Unauthorized action.');
        }
    }

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index()
    {
        $business_id = request()->session()->get('user.business_id');

        $this->authorizeAccountTypeManagement($business_id);

        if (request()->ajax()) {
            $query = AccountingAccountType::where('account_type', request()->input('account_type'))
                        ->forBusiness($business_id)
                        ->with('parent')
                        ->select(['name', 'description', 'id', 'business_id', 'parent_id', 'account_primary_type', 'chart_code', 'report_group', 'account_type']);

            return Datatables::of($query)
                ->editColumn('name', function ($row) {
                    $html = '';

                    if (empty($row->business_id)) {
                        $html = __('accounting::lang.'.$row->name);
                    } else {
                        $html = $row->name;
                    }

                    return $html;
                })
                ->editColumn('account_primary_type', function ($row) {
                    if ($row->account_type === 'account_class') return ucfirst(str_replace('_', ' ', (string) $row->report_group));
                    $types = AccountingAccountType::accounting_primary_type($row->business_id);
                    return $types[$row->account_primary_type]['label'] ?? __('accounting::lang.'.$row->account_primary_type);
                })
                ->addColumn('parent_type', function ($row) {
                    if (! empty($row->parent_id)) {
                        if (empty($row->business_id) && ! empty($row->description)) {
                            return __('accounting::lang.'.$row->parent->name);
                        } else {
                            return $row->parent->name;
                        }
                    }
                })
                ->editColumn('description', function ($row) {
                    if (empty($row->business_id) && ! empty($row->description)) {
                        return __('accounting::lang.'.$row->description);
                    } else {
                        return $row->description;
                    }
                })
                ->addColumn(
                    'action',
                    '@if(!empty($business_id))<button data-href="{{action(\'\Modules\Accounting\Http\Controllers\AccountTypeController@edit\', [$id])}}" class="tw-dw-btn tw-dw-btn-xs tw-dw-btn-outline tw-dw-btn-primary btn-modal" data-container="#edit_account_type_modal"><i class="glyphicon glyphicon-edit"></i> @lang("messages.edit")</button>
                        &nbsp;
                        <button data-href="{{action(\'\Modules\Accounting\Http\Controllers\AccountTypeController@destroy\', [$id])}}" class="tw-dw-btn tw-dw-btn-outline tw-dw-btn-xs tw-dw-btn-error delete_account_type_button"><i class="glyphicon glyphicon-trash"></i> @lang("messages.delete")</button>
                    @endif'
                )
                ->removeColumn('id')
                ->rawColumns(['action'])
                ->make(true);
        }
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create()
    {
        return view('accounting::create');
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  Request  $request
     * @return Response
     */
    public function store(Request $request)
    {
        $business_id = request()->session()->get('user.business_id');

        $this->authorizeAccountTypeManagement($business_id);

        try {
            DB::beginTransaction();
            Business::whereKey($business_id)->lockForUpdate()->firstOrFail();
            $request->validate([
                'name' => 'required|string|max:191',
                'account_type' => 'required|in:account_class,sub_type,detail_type',
            ]);
            $input = $request->only(['name', 'description', 'account_type', 'chart_code', 'report_group']);
            $input['business_id'] = $business_id;
            $input['created_by'] = $request->session()->get('user.id');

            if ($input['account_type'] === 'account_class') {
                $input['parent_id'] = null;
                $input['report_group'] = $request->input('report_group');
                if (! in_array($input['report_group'], ['asset', 'liability', 'equity', 'revenue', 'expenses', 'cost_of_goods_sold', 'non_operating_income', 'finance_costs'], true)) {
                    DB::rollBack();
                    return ['success' => false, 'msg' => 'Choose a valid report section for the account class.'];
                }
                [$rangeStart, $rangeEnd] = $this->parseCodeRange($request->input('chart_code'));
                $this->assertClassRangeAvailable($business_id, $rangeStart, $rangeEnd);
                $slug = \Illuminate\Support\Str::slug($input['name'], '_');
                if ($slug === '') $slug = substr(sha1($input['name']), 0, 12);
                $key = 'custom_'.$slug;
                if (AccountingAccountType::where('business_id', $business_id)->where('account_type', 'account_class')->where('account_primary_type', $key)->exists()
                    || array_key_exists($key, AccountingAccountType::accounting_primary_type($business_id))) {
                    DB::rollBack();
                    return ['success' => false, 'msg' => 'An account class with this name already exists.'];
                }
                foreach (config('accounting.accrual_chart') as $standardClass) {
                    if (mb_strtolower(trim($standardClass[0])) === mb_strtolower(trim($input['name']))) {
                        DB::rollBack();
                        return ['success' => false, 'msg' => 'An account class with this name already exists.'];
                    }
                }
                $input['account_primary_type'] = $key;
                $input['chart_code'] = $rangeStart.'-'.$rangeEnd;
            } elseif ($input['account_type'] === 'sub_type') {
                $input['parent_id'] = null;
                $classKey = (string) $request->input('account_primary_type');
                if (! array_key_exists($classKey, AccountingAccountType::accounting_primary_type($business_id))) {
                    DB::rollBack();
                    return ['success' => false, 'msg' => 'Choose a valid account class.'];
                }
                $input['account_primary_type'] = $classKey;
                if (AccountingAccountType::usesOnlyAccrualChart($business_id) || $request->filled('chart_code')) {
                    [$rangeStart, $rangeEnd] = $this->parseCodeRange($request->input('chart_code'));
                    $this->assertGroupRangeInsideClass($business_id, $classKey, $rangeStart, $rangeEnd);
                    $input['chart_code'] = $rangeStart.'-'.$rangeEnd;
                } else {
                    $input['chart_code'] = null;
                }
                $input['report_group'] = null;
            } else {
                $input['parent_id'] = $request->input('parent_id');
                $parent = AccountingAccountType::where('business_id', $business_id)
                    ->where('account_type', 'sub_type')->find($input['parent_id']);
                if (! $parent) {
                    DB::rollBack();
                    return ['success' => false, 'msg' => __('accounting::lang.choose_pdf_account_group')];
                }
                $input['account_primary_type'] = $parent->account_primary_type;
                $input['chart_code'] = null;
                $input['report_group'] = null;
            }

            $input['show_balance'] = ($input['account_type'] == 'sub_type') ? 1 : 0;

            $duplicate = AccountingAccountType::where('business_id', $business_id)
                ->where('account_type', $input['account_type'])
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($input['name']))])
                ->when($input['account_type'] === 'sub_type', function ($query) use ($input) { $query->where('account_primary_type', $input['account_primary_type']); })
                ->when($input['account_type'] === 'detail_type', function ($query) use ($input) { $query->where('parent_id', $input['parent_id']); })
                ->exists();
            if ($duplicate) {
                DB::rollBack();
                return ['success' => false, 'msg' => 'A level with this name already exists under the selected parent.'];
            }

            $account_type = AccountingAccountType::create($input);
            DB::commit();
            $output = ['success' => true,
                'data' => $account_type,
                'msg' => __('lang_v1.added_success'),
            ];
        } catch (\DomainException $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            $output = ['success' => false, 'msg' => $e->getMessage()];
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return $output;
    }

    private function parseCodeRange($value)
    {
        $parts = preg_split('/\D+/', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY);
        if (! in_array(count($parts), [1, 2], true) || collect($parts)->contains(function ($part) { return strlen($part) !== 4; })) {
            throw new \DomainException('Enter a four-digit code range, for example 1200-1299.');
        }
        $start = (int) $parts[0];
        $end = isset($parts[1]) ? (int) $parts[1] : $start;
        if ($end < $start) throw new \DomainException('Code range end must be greater than or equal to its start.');
        return [$start, $end];
    }

    private function assertClassRangeAvailable($businessId, $start, $end)
    {
        $ranges = [];
        foreach (config('accounting.accrual_chart') as $definition) {
            $ranges[] = $definition[1];
        }
        foreach (AccountingAccountType::where('business_id', $businessId)->where('account_type', 'account_class')->pluck('chart_code') as $range) {
            $ranges[] = $range;
        }
        foreach ($ranges as $range) {
            try { [$otherStart, $otherEnd] = $this->parseCodeRange($range); } catch (\Throwable $e) { continue; }
            if ($start <= $otherEnd && $end >= $otherStart) {
                throw new \DomainException('This code range overlaps an existing account class.');
            }
        }
        foreach (AccountingAccount::where('business_id', $businessId)->pluck('gl_code') as $code) {
            if (preg_match('/^\d{4}$/', (string) $code) && (int) $code >= $start && (int) $code <= $end) {
                throw new \DomainException('This code range overlaps an existing control ledger code.');
            }
        }
    }

    private function assertGroupRangeInsideClass($businessId, $classKey, $start, $end)
    {
        $class = AccountingAccountType::where('business_id', $businessId)->where('account_type', 'account_class')->where('account_primary_type', $classKey)->first();
        $classRange = $class ? $class->chart_code : (config('accounting.accrual_chart.'.$classKey)[1] ?? null);
        if (! $classRange) throw new \DomainException('Account class code range is missing.');
        [$classStart, $classEnd] = $this->parseCodeRange($classRange);
        if ($start < $classStart || $end > $classEnd) throw new \DomainException('Group range must stay inside the selected account class range.');

        $existing = AccountingAccountType::where('business_id', $businessId)->where('account_type', 'sub_type')->where('account_primary_type', $classKey)->pluck('chart_code');
        foreach ($existing as $range) {
            if (! $range) continue;
            [$otherStart, $otherEnd] = $this->parseCodeRange($range);
            if ($start <= $otherEnd && $end >= $otherStart) throw new \DomainException('This code range overlaps an existing group in the selected class.');
        }
        foreach (AccountingAccount::where('business_id', $businessId)->pluck('gl_code') as $code) {
            if (preg_match('/^\d{4}$/', (string) $code) && (int) $code >= $start && (int) $code <= $end) {
                throw new \DomainException('This code range overlaps an existing control ledger code.');
            }
        }
    }

    /**
     * Show the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function show($id)
    {
        return view('accounting::show');
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function edit($id)
    {
        $business_id = request()->session()->get('user.business_id');

        $this->authorizeAccountTypeManagement($business_id);

        $account_type = AccountingAccountType::where('business_id', $business_id)->forBusiness($business_id)->findOrFail($id);
        $account_sub_types = AccountingAccountType::where('account_type', 'sub_type')
                                              ->forBusiness($business_id)
                                               ->get();

        return view('accounting::account_type.edit')->with(compact('account_type', 'account_sub_types'));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return Response
     */
    public function update(Request $request, $id)
    {
        $business_id = request()->session()->get('user.business_id');

        $this->authorizeAccountTypeManagement($business_id);

        try {
            DB::beginTransaction();
            Business::whereKey($business_id)->lockForUpdate()->firstOrFail();
            $input = $request->only(['name', 'description']);

            $account_type = AccountingAccountType::where('business_id', $business_id)
                                            ->find($id);

            if (! $account_type) {
                abort(404);
            }

            if ($account_type->account_type === 'detail_type' && $request->filled('parent_id')) {
                $newParent = AccountingAccountType::where('business_id', $business_id)
                    ->where('account_type', 'sub_type')->findOrFail($request->input('parent_id'));
                $oldParent = AccountingAccountType::where('business_id', $business_id)->find($account_type->parent_id);

                if ($oldParent && $oldParent->account_primary_type !== $newParent->account_primary_type) {
                    DB::rollBack();
                    return ['success' => false, 'msg' => 'Detail type can only move within its existing account class.'];
                }
                if ($this->isTypeInUse($business_id, $account_type->id) && (int) $account_type->parent_id !== (int) $newParent->id) {
                    DB::rollBack();
                    return ['success' => false, 'msg' => 'This detail type is already used by accounts or journal history. Create a migration preview before moving it.'];
                }
                $input['parent_id'] = $newParent->id;
            }

            $account_type->update($input);
            DB::commit();
            $output = ['success' => true,
                'data' => $account_type,
                'msg' => __('lang_v1.updated_success'),
            ];
        } catch (\Exception $e) {
            if (DB::transactionLevel() > 0) DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return $output;
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return Response
     */
    private function isTypeInUse($business_id, $id)
    {
        $type = AccountingAccountType::where('business_id', $business_id)->find($id);
        if ($type && $type->account_type === 'account_class') {
            return AccountingAccount::where('business_id', $business_id)
                ->where('account_primary_type', $type->account_primary_type)->exists();
        }

        return AccountingAccount::where('business_id', $business_id)
            ->where(function ($query) use ($id) {
                $query->where('account_sub_type_id', $id)->orWhere('detail_type_id', $id);
            })->exists();
    }

    public function destroy($id)
    {
        $business_id = request()->session()->get('user.business_id');

        $this->authorizeAccountTypeManagement($business_id);

        if (request()->ajax()) {
            try {
                $type = AccountingAccountType::where('business_id', $business_id)->findOrFail($id);

                if ($this->isTypeInUse($business_id, $type->id)
                    || AccountingAccountType::where('business_id', $business_id)->where('parent_id', $type->id)->exists()) {
                    return ['success' => false, 'msg' => __('accounting::lang.account_type_in_use')];
                }

                $type->delete();

                $output = ['success' => true,
                    'msg' => __('lang_v1.deleted_success'),
                ];
            } catch (\Exception $e) {
                \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

                $output = ['success' => false,
                    'msg' => '__("messages.something_went_wrong")',
                ];
            }

            return $output;
        }
    }
}
