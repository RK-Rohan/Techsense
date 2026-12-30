<?php

namespace Modules\Accounting\Http\Controllers;

use App\Utils\ModuleUtil;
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
                        ->select(['name', 'description', 'id', 'business_id', 'parent_id', 'account_primary_type']);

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
                    return __('accounting::lang.'.$row->account_primary_type);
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
            $input = $request->only(['name', 'description', 'account_type']);
            $input['business_id'] = $business_id;
            $input['created_by'] = $request->session()->get('user.id');
            $input['parent_id'] = ($input['account_type'] == 'detail_type') ? $request->input('parent_id') : null;

            $input['account_primary_type'] = ($input['account_type'] == 'sub_type') ? $request->input('account_primary_type') : null;

            if (AccountingAccountType::usesOnlyAccrualChart($business_id)
                && ($input['account_type'] !== 'detail_type'
                    || ! AccountingAccountType::where('business_id', $business_id)->where('account_type', 'sub_type')->whereKey($input['parent_id'])->exists())) {
                return ['success' => false, 'msg' => __('accounting::lang.choose_pdf_account_group')];
            }

            $input['show_balance'] = ($input['account_type'] == 'sub_type') ? 1 : 0;

            $account_type = AccountingAccountType::create($input);
            $output = ['success' => true,
                'data' => $account_type,
                'msg' => __('lang_v1.added_success'),
            ];
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return $output;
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
                    return ['success' => false, 'msg' => 'Detail type can only move within its existing account class.'];
                }
                if ($this->isTypeInUse($business_id, $account_type->id) && (int) $account_type->parent_id !== (int) $newParent->id) {
                    return ['success' => false, 'msg' => 'This detail type is already used by accounts or journal history. Create a migration preview before moving it.'];
                }
                $input['parent_id'] = $newParent->id;
            }

            $account_type->update($input);
            $output = ['success' => true,
                'data' => $account_type,
                'msg' => __('lang_v1.updated_success'),
            ];
        } catch (\Exception $e) {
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
