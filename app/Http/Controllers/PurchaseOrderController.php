<?php

namespace App\Http\Controllers;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\CustomerGroup;
use App\Media;
use App\Models\Investor;
use App\PurchaseLine;
use App\ShippingLine;
use App\TaxRate;
use App\Transaction;
use App\User;
use App\Utils\BusinessUtil;
use App\Utils\ModuleUtil;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Spatie\Activitylog\Models\Activity;
use Yajra\DataTables\Facades\DataTables;

class PurchaseOrderController extends Controller
{
    /**
     * All Utils instance.
     */
    protected $productUtil;

    protected $transactionUtil;

    protected $moduleUtil;

    /**
     * Constructor
     *
     * @param  ProductUtils  $product
     * @return void
     */
    public function __construct(ProductUtil $productUtil, TransactionUtil $transactionUtil, BusinessUtil $businessUtil, ModuleUtil $moduleUtil)
    {
        $this->productUtil = $productUtil;
        $this->transactionUtil = $transactionUtil;
        $this->businessUtil = $businessUtil;
        $this->moduleUtil = $moduleUtil;

        $this->purchaseOrderStatuses = [
            'pending' => [
                'label' => __('lang_v1.pending'),
                'class' => 'bg-yellow',
            ],
            'ordered' => [
                'label' => __('lang_v1.ordered'),
                'class' => 'bg-info',
            ],
            'partial' => [
                'label' => __('lang_v1.partial'),
                'class' => 'bg-yellow',
            ],
            'completed' => [
                'label' => __('restaurant.completed'),
                'class' => 'bg-green',
            ],
        ];

        $this->shipping_status_colors = [
            'ordered' => 'bg-yellow',
            'packed' => 'bg-info',
            'shipped' => 'bg-navy',
            'delivered' => 'bg-green',
            'cancelled' => 'bg-red',
        ];
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $purchaseOrderViewAll = auth()->user()->can('purchase_order.view_all');
        $purchaseOrderViewOwn = auth()->user()->can('purchase_order.view_own');
        $salesOrderViewAll = auth()->user()->can('so.view_all');
        $salesOrderViewOwn = auth()->user()->can('so.view_own');
        $salesOrderCreate = auth()->user()->can('so.create');
        if (! $purchaseOrderViewAll && ! $purchaseOrderViewOwn && ! $salesOrderViewAll && ! $salesOrderViewOwn && ! $salesOrderCreate) {
            abort(403, 'Unauthorized action.');
        }

        $is_admin = $this->businessUtil->is_admin(auth()->user());
        $shipping_statuses = $this->transactionUtil->shipping_statuses();
        $business_id = request()->session()->get('user.business_id');
        if (request()->ajax()) {
            $purchase_orders = Transaction::leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
                    ->join(
                        'business_locations AS BS',
                        'transactions.location_id',
                        '=',
                        'BS.id'
                    )
                    ->leftJoin('purchase_lines as pl', 'transactions.id', '=', 'pl.transaction_id')
                    ->leftJoin('transaction_sell_lines as so_line', 'pl.sales_order_line_id', '=', 'so_line.id')
                    ->leftJoin('transactions as sales_order', function ($join) {
                        $join->on('sales_order.id', '=', 'so_line.transaction_id')
                            ->on('sales_order.business_id', '=', 'transactions.business_id')
                            ->where('sales_order.type', '=', 'sales_order');
                    })
                    ->leftJoin('users as u', 'transactions.created_by', '=', 'u.id')
                    ->where('transactions.business_id', $business_id)
                    ->where('transactions.type', 'purchase_order')
                    ->select(
                        'transactions.id',
                        'transactions.document',
                        'transactions.transaction_date',
                        'transactions.ref_no',
                        DB::raw("GROUP_CONCAT(DISTINCT sales_order.invoice_no ORDER BY sales_order.invoice_no SEPARATOR ', ') as sales_order_number"),
                        'transactions.custom_field_1',
                        'transactions.custom_field_2',
                        'transactions.custom_field_3',
                        'transactions.supplier_note',
                        'transactions.tracking_number',
                        DB::raw("(SELECT S.final_total FROM transactions AS S
                                WHERE S.business_id = transactions.business_id AND S.type = 'sell'
                                AND S.invoice_no = NULLIF(TRIM(transactions.custom_field_3), '')
                                ORDER BY S.id DESC LIMIT 1) as client_po_amount"),
                        //Subqueries, not joins, so the payment sums above are not multiplied.
                        DB::raw(<<<'SQL'
                            (SELECT GROUP_CONCAT(SL.name ORDER BY SL.name SEPARATOR ', ')
                            FROM shipping_lines AS SL
                            WHERE SL.business_id = transactions.business_id
                            AND (FIND_IN_SET(SL.id, REPLACE(REPLACE(REPLACE(REPLACE(transactions.shipping_line_ids, '[', ''), ']', ''), ' ', ''), '"', ''))
                                OR (COALESCE(TRIM(transactions.shipping_line_ids), '') IN ('', '[]', 'null') AND SL.id = transactions.shipping_line_id))) as shipping_line
                            SQL),
                        DB::raw("(SELECT GROUP_CONCAT(COALESCE(I.name, '') ORDER BY PI.id SEPARATOR '||') FROM purchase_investors AS PI
                                LEFT JOIN investors AS I ON I.id = PI.investor_id WHERE PI.transaction_id = transactions.id) as investor_names"),
                        DB::raw("(SELECT GROUP_CONCAT(PI.amount ORDER BY PI.id SEPARATOR '||') FROM purchase_investors AS PI
                                WHERE PI.transaction_id = transactions.id) as investor_amounts"),
                        //Purchases saved before multiple investors had only this one.
                        DB::raw('(SELECT I.name FROM investors AS I WHERE I.id = transactions.investor_id) as legacy_investor_name'),
                        'transactions.status',
                        'contacts.name',
                        'contacts.supplier_business_name',
                        'transactions.final_total',
                        'BS.name as location_name',
                        'transactions.pay_term_number',
                        'transactions.pay_term_type',
                        'transactions.shipping_status',
                        DB::raw('(SELECT COALESCE(SUM(tp.amount), 0) FROM transaction_payments tp WHERE tp.transaction_id = transactions.id) as total_paid'),
                        DB::raw("CONCAT(COALESCE(u.surname, ''),' ',COALESCE(u.first_name, ''),' ',COALESCE(u.last_name,'')) as added_by"),
                        DB::raw('SUM(pl.quantity - pl.po_quantity_purchased) as po_qty_remaining')
                    )
                    ->groupBy('transactions.id');

            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $purchase_orders->whereIn('transactions.location_id', $permitted_locations);
            }

            if (! empty(request()->supplier_id)) {
                $purchase_orders->where('contacts.id', request()->supplier_id);
            }
            if (! empty(request()->location_id)) {
                $purchase_orders->where('transactions.location_id', request()->location_id);
            }

            if (! empty(request()->status)) {
                $purchase_orders->where('transactions.status', request()->status);
            }

            if (! empty(request()->from_dashboard)) {
                $purchase_orders->where('transactions.status', '!=', 'completed')
                    ->orHavingRaw('po_qty_remaining > 0');
            }

            if (! empty(request()->start_date) && ! empty(request()->end_date)) {
                $start = request()->start_date;
                $end = request()->end_date;
                $purchase_orders->whereDate('transactions.transaction_date', '>=', $start)
                            ->whereDate('transactions.transaction_date', '<=', $end);
            }

            if (! $purchaseOrderViewAll) {
                $userId = (int) request()->session()->get('user.id');
                $purchase_orders->where(function ($access) use ($purchaseOrderViewOwn, $salesOrderViewAll, $salesOrderViewOwn, $salesOrderCreate, $business_id, $userId) {
                    $hasScope = false;
                    $addLinkedSalesOrderScope = function ($method, $ownSalesOrdersOnly) use ($access, $business_id, $userId) {
                        $this->addLinkedSalesOrderExists($access, $method, $ownSalesOrdersOnly, $business_id, $userId);
                    };

                    if ($purchaseOrderViewOwn) {
                        $access->where('transactions.created_by', $userId);
                        $hasScope = true;
                    }
                    if ($salesOrderViewAll) {
                        $addLinkedSalesOrderScope($hasScope ? 'orWhereExists' : 'whereExists', false);
                        $hasScope = true;
                    }
                    if ($salesOrderViewOwn) {
                        $addLinkedSalesOrderScope($hasScope ? 'orWhereExists' : 'whereExists', true);
                        $hasScope = true;
                    }
                    if ($salesOrderCreate) {
                        $method = $hasScope ? 'orWhere' : 'where';
                        $access->{$method}(function ($ownPurchaseOrder) use ($business_id, $userId) {
                            $ownPurchaseOrder->where('transactions.created_by', $userId);
                            $this->addLinkedSalesOrderExists($ownPurchaseOrder, 'whereExists', false, $business_id, $userId);
                        });
                        $hasScope = true;
                    }
                    if (! $hasScope) $access->whereRaw('1 = 0');
                });
            }

            if (! empty(request()->input('shipping_status'))) {
                $purchase_orders->where('transactions.shipping_status', request()->input('shipping_status'));
            }

            $canViewPurchaseOrder = $purchaseOrderViewAll || $purchaseOrderViewOwn || $salesOrderViewAll || $salesOrderViewOwn || $salesOrderCreate;
            return Datatables::of($purchase_orders)
                ->addColumn('action', function ($row) use ($is_admin, $canViewPurchaseOrder) {
                    $html = '<div class="btn-group">
                            <button type="button" class="btn btn-info dropdown-toggle btn-xs" 
                                data-toggle="dropdown" aria-expanded="false">'.
                                __('messages.actions').
                                '<span class="caret"></span><span class="sr-only">Toggle Dropdown
                                </span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-left" role="menu">';
                    if ($canViewPurchaseOrder) {
                        $html .= '<li><a href="#" data-href="'.action([\App\Http\Controllers\PurchaseOrderController::class, 'show'], [$row->id]).'" class="btn-modal" data-container=".view_modal"><i class="fas fa-eye" aria-hidden="true"></i>'.__('messages.view').'</a></li>';

                        $html .= '<li><a href="#" class="print-invoice" data-href="'.action([\App\Http\Controllers\PurchaseController::class, 'printInvoice'], [$row->id]).'"><i class="fas fa-print" aria-hidden="true"></i>'.__('messages.print').'</a></li>';
                    }
                    if ($canViewPurchaseOrder) {
                        $html .= '<li><a href="'.route('purchaseOrder.downloadPdf', [$row->id]).'" target="_blank"><i class="fas fa-print" aria-hidden="true"></i> '.__('lang_v1.download_pdf').'</a></li>';
                    }
                    if (auth()->user()->can('purchase.create')
                        && in_array($row->status, ['pending', 'ordered', 'partial'], true)
                        && (float) $row->po_qty_remaining > 0.00001) {
                        $html .= '<li><a href="'.action([\App\Http\Controllers\PurchaseController::class, 'create'], ['purchase_order_id' => $row->id]).'"><i class="fas fa-truck" aria-hidden="true"></i> Receive Items</a></li>';
                    }
                    if (auth()->user()->can('purchase.payments') && in_array($row->status, ['pending', 'ordered', 'partial'], true)) {
                        if ((float) $row->final_total > (float) $row->total_paid) {
                            $html .= '<li><a href="'.action([\App\Http\Controllers\TransactionPaymentController::class, 'addPayment'], [$row->id]).'" class="add_payment_modal"><i class="fas fa-money-bill-alt" aria-hidden="true"></i> '.__('purchase.add_payment').'</a></li>';
                        }
                        if ((float) $row->total_paid > 0) {
                            $html .= '<li><a href="'.action([\App\Http\Controllers\TransactionPaymentController::class, 'show'], [$row->id]).'" class="view_payment_modal"><i class="fas fa-money-bill-alt" aria-hidden="true"></i> '.__('purchase.view_payments').'</a></li>';
                        }
                    }
                    if (auth()->user()->can('purchase_order.update')) {
                        $html .= '<li><a href="'.action([\App\Http\Controllers\PurchaseOrderController::class, 'edit'], [$row->id]).'"><i class="fas fa-edit"></i>'.__('messages.edit').'</a></li>';
                    }
                    if (auth()->user()->can('purchase_order.delete')) {
                        $html .= '<li><a href="'.action([\App\Http\Controllers\PurchaseOrderController::class, 'destroy'], [$row->id]).'" class="delete-purchase-order"><i class="fas fa-trash"></i>'.__('messages.delete').'</a></li>';
                    }

                    if ($is_admin || auth()->user()->hasAnyPermission(['access_shipping', 'access_own_shipping', 'access_commission_agent_shipping'])) {
                        $html .= '<li><a href="#" data-href="'.action([\App\Http\Controllers\SellController::class, 'editShipping'], [$row->id]).'" class="btn-modal" data-container=".view_modal"><i class="fas fa-truck" aria-hidden="true"></i>'.__('lang_v1.edit_shipping').'</a></li>';
                    }

                    if ($canViewPurchaseOrder && ! empty($row->document)) {
                        $document_name = ! empty(explode('_', $row->document, 2)[1]) ? explode('_', $row->document, 2)[1] : $row->document;
                        $html .= '<li><a href="'.url('uploads/documents/'.$row->document).'" download="'.$document_name.'"><i class="fas fa-download" aria-hidden="true"></i>'.__('purchase.download_document').'</a></li>';
                        if (isFileImage($document_name)) {
                            $html .= '<li><a href="#" data-href="'.url('uploads/documents/'.$row->document).'" class="view_uploaded_document"><i class="fas fa-image" aria-hidden="true"></i>'.__('lang_v1.view_document').'</a></li>';
                        }
                    }

                    $html .= '<li><a href="#" data-href="'.action([\App\Http\Controllers\NotificationController::class, 'getTemplate'], ['transaction_id' => $row->id, 'template_for' => 'purchase_order']).'" class="btn-modal" data-container=".view_modal"><i class="fas fa-envelope" aria-hidden="true"></i> '.__('lang_v1.send_notification').'</a></li>';

                    $html .= '</ul></div>';

                    return $html;
                })
                ->removeColumn('id')
                ->editColumn(
                    'final_total',
                    '<span class="final_total" data-orig-value="{{$final_total}}">@format_currency($final_total)</span>'
                )
                ->addColumn('transaction_time', '{{@format_time($transaction_date)}}')
                ->editColumn('client_po_amount', fn ($row) => $row->client_po_amount === null ? '' : $this->transactionUtil->num_f($row->client_po_amount, true))
                ->addColumn('payment_due', fn ($row) => $this->transactionUtil->num_f(max(0, $row->final_total - $row->total_paid), true))
                ->addColumn('payment_status', function ($row) {
                    $payment_status = $row->total_paid >= $row->final_total ? 'paid' : ($row->total_paid > 0 ? 'partial' : 'due');
                    $status_classes = [
                        'paid' => 'bg-green',
                        'partial' => 'bg-yellow',
                        'due' => 'bg-info',
                    ];
                    $label = e(__('lang_v1.'.$payment_status));
                    $class = $status_classes[$payment_status] ?? 'bg-gray';

                    return '<a href="'.action([\App\Http\Controllers\TransactionPaymentController::class, 'show'], [$row->id]).'" class="btn btn-xs '.$class.' view_payment_modal payment-status-label" style="color:#fff;" data-orig-value="'.$payment_status.'" data-status-name="'.$label.'">'.$label.'</a>';
                })
                ->addColumn('investor_name', fn ($row) => $row->investor_names === null ? ($row->legacy_investor_name ?? '') : str_replace('||', ', ', $row->investor_names))
                ->addColumn('investor_amount', fn ($row) => $row->investor_amounts === null ? '' : collect(explode('||', $row->investor_amounts))->map(fn ($amount) => $this->transactionUtil->num_f($amount, true))->implode(', '))
                ->editColumn('transaction_date', '{{@format_date($transaction_date)}}')
                ->editColumn('po_qty_remaining', '{{@format_quantity($po_qty_remaining)}}')
                ->editColumn('name', '@if(!empty($supplier_business_name)) {{$supplier_business_name}}, <br> @endif {{$name}}')
                ->editColumn('status', function ($row) use ($is_admin) {
                    $status = '';
                    $order_statuses = $this->purchaseOrderStatuses;
                    if (array_key_exists($row->status, $order_statuses)) {
                        if ($is_admin && $row->status != 'completed') {
                            $status = '<span class="edit-po-status label '.$order_statuses[$row->status]['class']
                            .'" data-href="'.action([\App\Http\Controllers\PurchaseOrderController::class, 'getEditPurchaseOrderStatus'], ['id' => $row->id]).'">'.$order_statuses[$row->status]['label'].'</span>';
                        } else {
                            $status = '<span class="label '.$order_statuses[$row->status]['class']
                            .'" >'.$order_statuses[$row->status]['label'].'</span>';
                        }
                    }

                    return $status;
                })
                ->editColumn('shipping_status', function ($row) use ($shipping_statuses) {
                    $status_color = ! empty($this->shipping_status_colors[$row->shipping_status]) ? $this->shipping_status_colors[$row->shipping_status] : 'bg-gray';
                    $status = ! empty($row->shipping_status) ? '<a href="#" class="btn-modal" data-href="'.action([\App\Http\Controllers\SellController::class, 'editShipping'], [$row->id]).'" data-container=".view_modal"><span class="label '.$status_color.'">'.$shipping_statuses[$row->shipping_status].'</span></a>' : '';

                    return $status;
                })
                ->setRowAttr([
                    'data-href' => function ($row) {
                        return  action([\App\Http\Controllers\PurchaseOrderController::class, 'show'], [$row->id]);
                    }, ])
                ->rawColumns(['final_total', 'action', 'ref_no', 'name', 'status', 'payment_status', 'shipping_status'])
                ->make(true);
        }

        $business_locations = BusinessLocation::forDropdown($business_id);
        $suppliers = Contact::suppliersDropdown($business_id, false);
        $purchaseOrderStatuses = [];
        foreach ($this->purchaseOrderStatuses as $key => $value) {
            $purchaseOrderStatuses[$key] = $value['label'];
        }

        return view('purchase_order.index')->with(compact('business_locations', 'suppliers', 'purchaseOrderStatuses', 'shipping_statuses'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $canCreateLinkedPurchaseOrder = request()->filled('sales_order_id') && auth()->user()->can('so.create');
        if (! auth()->user()->can('purchase_order.create') && ! $canCreateLinkedPurchaseOrder) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $taxes = TaxRate::where('business_id', $business_id)
                        ->ExcludeForTaxGroup()
                        ->get();

        $business_locations = BusinessLocation::forDropdown($business_id, false, true);
        $bl_attributes = $business_locations['attributes'];
        $business_locations = $business_locations['locations'];

        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

        $types = [];
        if (auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }
        $customer_groups = CustomerGroup::forDropdown($business_id);

        $business_details = $this->businessUtil->getDetails($business_id);
        $shortcuts = json_decode($business_details->keyboard_shortcuts, true);

        $shipping_statuses = $this->transactionUtil->shipping_statuses();
        $shipping_lines = ShippingLine::forDropdown($business_id);
        $investors = Investor::orderBy('name')->pluck('name', 'id');

        //Added check because $users is of no use if enable_contact_assign if false
        $users = config('constants.enable_contact_assign') ? User::forDropdown($business_id, false, false, false, true) : [];

        $common_settings = ! empty(session('business.common_settings')) ? session('business.common_settings') : [];
        $custom_labels = json_decode(session('business.custom_labels'), true) ?: [];
        $sales_order = null;
        $sales_order_purchase_items = [];
        $sales_order_purchase_custom_fields = [];
        $purchase_order_location_id = session('user.location_id');
        if (request()->filled('sales_order_id')) {
            $sales_order = Transaction::where('business_id', $business_id)->where('type', 'sales_order')
                ->where('receipt_fulfillment_enabled', 1)->with(['sell_lines', 'contact'])->findOrFail(request()->input('sales_order_id'));
            $purchase_order_location_id = $sales_order->location_id;

            foreach ($sales_order->sell_lines->whereNull('parent_sell_line_id') as $sales_order_line) {
                $already_purchased = (float) PurchaseLine::where('sales_order_line_id', $sales_order_line->id)->sum('quantity');
                $remaining_quantity = max(0, (float) $sales_order_line->quantity - $already_purchased);

                if ($remaining_quantity > 0.00001) {
                    $sales_order_purchase_items[] = [
                        'product_id' => (int) $sales_order_line->product_id,
                        'variation_id' => (int) $sales_order_line->variation_id,
                        'sales_order_line_id' => (int) $sales_order_line->id,
                        'quantity' => $remaining_quantity,
                    ];
                }
            }

            $companyName = $sales_order->contact
                ? (trim((string) $sales_order->contact->supplier_business_name) ?: $sales_order->contact->name)
                : '';
            $sellCustomLabels = $custom_labels['sell'] ?? [];
            $purchaseCustomLabels = $custom_labels['purchase'] ?? [];
            $companyField = collect([1, 2, 3, 4])->first(function ($index) use ($purchaseCustomLabels) {
                return stripos($purchaseCustomLabels['custom_field_'.$index] ?? '', 'company name') !== false;
            });
            if (! $companyField && empty($purchaseCustomLabels['custom_field_1'])) {
                $companyField = 1;
            }
            $purchasePoField = collect([1, 2, 3, 4])->first(function ($index) use ($purchaseCustomLabels) {
                return preg_match('/\bp\.?\s?o\b|client\s*p\.?\s?o/i', $purchaseCustomLabels['custom_field_'.$index] ?? '');
            });
            if (! $purchasePoField && empty($purchaseCustomLabels['custom_field_2'])) {
                $purchasePoField = 2;
            }
            $sellPoField = collect([1, 2, 3, 4, 5, 6])->first(function ($index) use ($sellCustomLabels) {
                return preg_match('/\bp\.?\s?o\b|client\s*p\.?\s?o/i', $sellCustomLabels['custom_field_'.$index] ?? '');
            });

            if ($companyField) {
                $sales_order_purchase_custom_fields[$companyField] = $companyName;
            }
            if ($purchasePoField && $sellPoField) {
                $sales_order_purchase_custom_fields[$purchasePoField] = (string) $sales_order->{'custom_field_'.$sellPoField};
            }
        }

        if (! empty($sales_order)) {
            abort_unless($business_locations->has($sales_order->location_id), 403, 'You cannot create a Purchase Order for this Sales Order location.');
        } elseif (empty($purchase_order_location_id) || ! $business_locations->has($purchase_order_location_id)) {
            $purchase_order_location_id = $business_locations->keys()->first();
        }

        return view('purchase_order.create')
            ->with(compact('taxes', 'business_locations', 'currency_details', 'customer_groups', 'types', 'shortcuts', 'bl_attributes', 'shipping_statuses', 'shipping_lines', 'investors', 'users', 'common_settings', 'custom_labels', 'sales_order', 'sales_order_purchase_items', 'sales_order_purchase_custom_fields', 'purchase_order_location_id'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        $canCreateLinkedPurchaseOrder = $request->filled('sales_order_id') && auth()->user()->can('so.create');
        if (! auth()->user()->can('purchase_order.create') && ! $canCreateLinkedPurchaseOrder) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');

            //Check if subscribed or not
            if (! $this->moduleUtil->isSubscribed($business_id)) {
                return $this->moduleUtil->expiredResponse(action([\App\Http\Controllers\PurchaseController::class, 'index']));
            }

            $transaction_data = $request->only(['ref_no', 'contact_id', 'transaction_date', 'total_before_tax', 'location_id', 'discount_type', 'discount_amount', 'tax_id', 'tax_amount', 'shipping_details', 'shipping_charges', 'final_total', 'additional_notes', 'exchange_rate', 'pay_term_number', 'pay_term_type', 'shipping_address', 'shipping_status', 'delivered_to', 'delivery_date', 'purchase_requisition_ids', 'tracking_number', 'custom_field_1', 'custom_field_2', 'custom_field_3', 'custom_field_4', 'supplier_note']);

            $exchange_rate = $transaction_data['exchange_rate'];
            $permitted_locations = auth()->user()->permitted_locations();
            $location_rule = Rule::exists('business_locations', 'id')->where(function ($query) use ($business_id, $permitted_locations) {
                $query->where('business_id', $business_id);
                if ($permitted_locations !== 'all') {
                    $query->whereIn('id', $permitted_locations);
                }
            });

            if ($request->has('shipping_custom_field_1')) {
                $transaction_data['shipping_custom_field_1'] = $request->input('shipping_custom_field_1');
            }
            if ($request->has('shipping_custom_field_2')) {
                $transaction_data['shipping_custom_field_2'] = $request->input('shipping_custom_field_2');
            }
            if ($request->has('shipping_custom_field_3')) {
                $transaction_data['shipping_custom_field_3'] = $request->input('shipping_custom_field_3');
            }
            if ($request->has('shipping_custom_field_4')) {
                $transaction_data['shipping_custom_field_4'] = $request->input('shipping_custom_field_4');
            }
            if ($request->has('shipping_custom_field_5')) {
                $transaction_data['shipping_custom_field_5'] = $request->input('shipping_custom_field_5');
            }

            //Reverse exchange rate and save it.
            //$transaction_data['exchange_rate'] = $transaction_data['exchange_rate'];

            //TODO: Check for "Undefined index: total_before_tax" issue
            //Adding temporary fix by validating
            $request->validate([
                'contact_id' => 'required',
                'transaction_date' => 'required',
                'total_before_tax' => 'required',
                'location_id' => ['required', $location_rule],
                'final_total' => 'required',
                'investors' => 'nullable|array',
                'investors.*.investor_id' => 'nullable|integer|exists:investors,id',
                'investors.*.amount' => 'nullable|string|max:50',
                'shipping_line_ids' => 'nullable|array',
                'shipping_line_ids.*' => ['integer', Rule::exists('shipping_lines', 'id')->where(function ($query) use ($business_id) {
                    $query->where('business_id', $business_id);
                })],
            ]);

            $user_id = $request->session()->get('user.id');
            $enable_product_editing = $request->session()->get('business.enable_editing_product_from_purchase');

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);
            $shipping_line_ids = array_values(array_unique(array_filter((array) $request->input('shipping_line_ids'), 'is_numeric')));
            $transaction_data['shipping_line_ids'] = $shipping_line_ids ?: null;
            $transaction_data['shipping_line_id'] = $shipping_line_ids[0] ?? null;
            $purchase_investors = collect($request->input('investors', []))
                ->filter(function ($row) {
                    return ! empty($row['investor_id']);
                })
                ->map(function ($row) use ($currency_details) {
                    return [
                        'investor_id' => (int) $row['investor_id'],
                        'amount' => $this->productUtil->num_uf($row['amount'] ?? 0, $currency_details),
                    ];
                })
                ->values()
                ->all();
            $transaction_data['investor_id'] = $purchase_investors[0]['investor_id'] ?? null;

            //unformat input values
            $transaction_data['total_before_tax'] = $this->productUtil->num_uf($transaction_data['total_before_tax'], $currency_details) * $exchange_rate;

            // If discount type is fixed them multiply by exchange rate, else don't
            if ($transaction_data['discount_type'] == 'fixed') {
                $transaction_data['discount_amount'] = $this->productUtil->num_uf($transaction_data['discount_amount'], $currency_details) * $exchange_rate;
            } elseif ($transaction_data['discount_type'] == 'percentage') {
                $transaction_data['discount_amount'] = $this->productUtil->num_uf($transaction_data['discount_amount'], $currency_details);
            } else {
                $transaction_data['discount_amount'] = 0;
            }

            $transaction_data['tax_amount'] = $this->productUtil->num_uf($transaction_data['tax_amount'], $currency_details) * $exchange_rate;
            $transaction_data['shipping_charges'] = $this->productUtil->num_uf($transaction_data['shipping_charges'], $currency_details) * $exchange_rate;
            $transaction_data['final_total'] = $this->productUtil->num_uf($transaction_data['final_total'], $currency_details) * $exchange_rate;

            $transaction_data['business_id'] = $business_id;
            $transaction_data['created_by'] = $user_id;
            $transaction_data['type'] = 'purchase_order';
            $transaction_data['status'] = $request->filled('sales_order_id') ? 'pending' : 'ordered';
            $transaction_data['shipping_status'] = $request->input('shipping_status') ?: 'none';
            $transaction_data['transaction_date'] = $this->productUtil->uf_date($transaction_data['transaction_date'], true);
            $transaction_data['delivery_date'] = ! empty($transaction_data['delivery_date']) ? $this->productUtil->uf_date($transaction_data['delivery_date'], true) : null;

            if ($request->input('additional_expense_value_1') != '') {
                $transaction_data['additional_expense_key_1'] = $request->input('additional_expense_key_1');
                $transaction_data['additional_expense_value_1'] = $this->productUtil->num_uf($request->input('additional_expense_value_1'), $currency_details) * $exchange_rate;
            }

            if ($request->input('additional_expense_value_2') != '') {
                $transaction_data['additional_expense_key_2'] = $request->input('additional_expense_key_2');
                $transaction_data['additional_expense_value_2'] = $this->productUtil->num_uf($request->input('additional_expense_value_2'), $currency_details) * $exchange_rate;
            }

            if ($request->input('additional_expense_value_3') != '') {
                $transaction_data['additional_expense_key_3'] = $request->input('additional_expense_key_3');
                $transaction_data['additional_expense_value_3'] = $this->productUtil->num_uf($request->input('additional_expense_value_3'), $currency_details) * $exchange_rate;
            }

            if ($request->input('additional_expense_value_4') != '') {
                $transaction_data['additional_expense_key_4'] = $request->input('additional_expense_key_1');
                $transaction_data['additional_expense_value_4'] = $this->productUtil->num_uf($request->input('additional_expense_value_4'), $currency_details) * $exchange_rate;
            }

            DB::beginTransaction();

            //Update reference count
            $ref_count = $this->productUtil->setAndGetReferenceCount($transaction_data['type']);
            //Generate reference number
            if (empty($transaction_data['ref_no'])) {
                $transaction_data['ref_no'] = $this->productUtil->generateReferenceNumber($transaction_data['type'], $ref_count);
            }

            $transaction = Transaction::create($transaction_data);

            foreach ($purchase_investors as $purchase_investor) {
                $transaction->purchase_investors()->create($purchase_investor + ['business_id' => $business_id]);
            }

            $purchase_lines = [];
            $purchases = $request->input('purchases');

            $this->productUtil->createOrUpdatePurchaseLines($transaction, $purchases, $currency_details, $enable_product_editing);

            // A PO opened from a Sales Order is an explicit procurement relationship.
            // Auto-link only unambiguous product/variation lines; ambiguous duplicates remain unlinked.
            if ($request->filled('sales_order_id')) {
                $salesOrder = Transaction::where('business_id', $business_id)->where('type', 'sales_order')
                    ->where('receipt_fulfillment_enabled', 1)->lockForUpdate()->findOrFail($request->input('sales_order_id'));
                if ((int) $salesOrder->location_id !== (int) $transaction->location_id) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['sales_order_id' => 'Purchase Order location must match the Sales Order location.']);
                }
                foreach ($transaction->purchase_lines as $poLine) {
                    $matches = $salesOrder->sell_lines->filter(function ($soLine) use ($poLine) {
                        return (int) $soLine->product_id === (int) $poLine->product_id && (int) $soLine->variation_id === (int) $poLine->variation_id;
                    });
                    if ($matches->count() !== 1) {
                        continue;
                    }
                    $soLine = $matches->first();
                    $alreadyPurchased = (float) PurchaseLine::where('sales_order_line_id', $soLine->id)->sum('quantity');
                    if ($alreadyPurchased + (float) $poLine->quantity <= (float) $soLine->quantity + 0.00001) {
                        $poLine->sales_order_line_id = $soLine->id;
                        $poLine->save();
                    }
                }
            }

            if (! empty($transaction->purchase_requisition_ids)) {
                $this->transactionUtil->updatePurchaseOrderStatus($transaction->purchase_requisition_ids);
            }

            $this->transactionUtil->activityLog($transaction, 'added');

            DB::commit();

            $output = ['success' => 1,
                'msg' => __('lang_v1.added_success'),
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => 0,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return redirect()->action([\App\Http\Controllers\PurchaseOrderController::class, 'index'])->with('status', $output);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        $business_id = request()->session()->get('user.business_id');
        $taxes = TaxRate::where('business_id', $business_id)
                            ->pluck('name', 'id');
        $query = Transaction::where('business_id', $business_id)
                                ->where('type', 'purchase_order')
                                ->where('id', $id)
                                ->with(
                                    'contact',
                                    'purchase_lines',
                                    'purchase_lines.product',
                                    'purchase_lines.product.unit',
                                    'purchase_lines.variations',
                                    'purchase_lines.variations.product_variation',
                                    'purchase_lines.sub_unit',
                                    'location',
                                    'tax'
                                );
        $purchase = $query->firstOrFail();

        $canViewPurchaseOrder = auth()->user()->can('purchase_order.view_all')
            || (auth()->user()->can('purchase_order.view_own')
                && (int) $purchase->created_by === (int) request()->session()->get('user.id'));

        if (! $canViewPurchaseOrder) {
            $salesOrderLineIds = $purchase->purchase_lines->pluck('sales_order_line_id')->filter()->unique()->values();
            if ($salesOrderLineIds->isNotEmpty()) {
                $linkedSalesOrders = Transaction::where('business_id', $business_id)
                    ->where('type', 'sales_order')
                    ->whereHas('sell_lines', function ($salesLines) use ($salesOrderLineIds) {
                        $salesLines->whereIn('transaction_sell_lines.id', $salesOrderLineIds->all());
                    });

                $canViewViaSalesOrder = false;
                if (auth()->user()->can('so.view_all')) {
                    $canViewViaSalesOrder = (clone $linkedSalesOrders)->exists();
                } elseif (auth()->user()->can('so.view_own')) {
                    $canViewViaSalesOrder = (clone $linkedSalesOrders)
                        ->where('created_by', request()->session()->get('user.id'))->exists();
                }
                $canViewOwnCreatedPurchaseOrder = auth()->user()->can('so.create')
                    && (int) $purchase->created_by === (int) request()->session()->get('user.id')
                    && (clone $linkedSalesOrders)->exists();
                $canViewPurchaseOrder = $canViewViaSalesOrder || $canViewOwnCreatedPurchaseOrder;
            }
        }

        abort_unless($canViewPurchaseOrder, 403, 'You do not have access to this Purchase Order.');

        foreach ($purchase->purchase_lines as $key => $value) {
            if (! empty($value->sub_unit_id)) {
                $formated_purchase_line = $this->productUtil->changePurchaseLineUnit($value, $business_id);
                $purchase->purchase_lines[$key] = $formated_purchase_line;
            }
        }

        $purchase_taxes = [];
        if (! empty($purchase->tax)) {
            if ($purchase->tax->is_tax_group) {
                $purchase_taxes = $this->transactionUtil->sumGroupTaxDetails($this->transactionUtil->groupTaxDetails($purchase->tax, $purchase->tax_amount));
            } else {
                $purchase_taxes[$purchase->tax->name] = $purchase->tax_amount;
            }
        }

        $activities = Activity::forSubject($purchase)
           ->with(['causer', 'subject'])
           ->latest()
           ->get();

        $shipping_statuses = $this->transactionUtil->shipping_statuses();
        $status_color_in_activity = $this->purchaseOrderStatuses;
        $po_statuses = $this->purchaseOrderStatuses;

        return view('purchase_order.show')
                ->with(compact('taxes', 'purchase', 'purchase_taxes', 'activities', 'shipping_statuses', 'status_color_in_activity', 'po_statuses'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        if (! auth()->user()->can('purchase_order.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $business = Business::find($business_id);

        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

        $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();
        $query = Transaction::where('business_id', $business_id)
                    ->where('type', 'purchase_order')
                    ->where('id', $id)
                    ->with(
                        'contact',
                        'purchase_lines',
                        'purchase_investors',
                        'purchase_lines.product',
                        'purchase_lines.product.unit',
                        //'purchase_lines.product.unit.sub_units',
                        'purchase_lines.variations',
                        'purchase_lines.variations.product_variation',
                        'location',
                        'purchase_lines.sub_unit',
                        'purchase_lines.purchase_requisition_line'
                    );

        if (! auth()->user()->can('purchase_order.view_all') && auth()->user()->can('purchase_order.view_own')) {
            $query->where('transactions.created_by', request()->session()->get('user.id'));
        }

        $purchase = $query->firstOrFail();

        foreach ($purchase->purchase_lines as $key => $value) {
            if (! empty($value->sub_unit_id)) {
                $formated_purchase_line = $this->productUtil->changePurchaseLineUnit($value, $business_id);
                $purchase->purchase_lines[$key] = $formated_purchase_line;
            }
        }

        $business_locations = BusinessLocation::forDropdown($business_id);

        $types = [];
        if (auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }
        $customer_groups = CustomerGroup::forDropdown($business_id);

        $business_details = $this->businessUtil->getDetails($business_id);
        $shortcuts = json_decode($business_details->keyboard_shortcuts, true);

        $shipping_statuses = $this->transactionUtil->shipping_statuses();

        //Added check because $users is of no use if enable_contact_assign if false
        $users = config('constants.enable_contact_assign') ? User::forDropdown($business_id, false, false, false, true) : [];

        $delivery_date = ! empty($purchase->delivery_date) ? $this->productUtil->format_date($purchase->delivery_date, true) : null;

        $common_settings = ! empty(session('business.common_settings')) ? session('business.common_settings') : [];

        $purchase_requisitions = null;
        if (! empty($common_settings['enable_purchase_requisition'])) {
            $purchase_requisitions = Transaction::where('business_id', $business_id)
                                        ->where('type', 'purchase_requisition')
                                        ->where('location_id', $purchase->location_id)
                                        ->where(function ($q) use ($purchase) {
                                            $q->where('status', '!=', 'completed');

                                            if (! empty($purchase->purchase_requisition_ids)) {
                                                $q->orWhereIn('id', $purchase->purchase_requisition_ids);
                                            }
                                        })
                                        ->pluck('ref_no', 'id');
        }

        $shipping_lines = ShippingLine::forDropdown($business_id);
        $investors = Investor::orderBy('name')->pluck('name', 'id');
        $purchase_investors = $purchase->purchase_investors->map(function ($row) use ($currency_details) {
            return (object) [
                'investor_id' => $row->investor_id,
                'amount' => number_format($row->amount, session('business.currency_precision', 2), $currency_details->decimal_separator, $currency_details->thousand_separator),
            ];
        });
        if ($purchase_investors->isEmpty() && $purchase->investor_id) {
            $purchase_investors = collect([(object) ['investor_id' => $purchase->investor_id, 'amount' => 0]]);
        }

        return view('purchase_order.edit')
            ->with(compact(
                'taxes',
                'purchase',
                'business_locations',
                'business',
                'currency_details',
                'customer_groups',
                'types',
                'shortcuts',
                'shipping_statuses', 'users',
                'shipping_lines', 'investors', 'purchase_investors',
                'delivery_date',
                'common_settings',
                'purchase_requisitions'
            ));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        if (! auth()->user()->can('purchase_order.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        $enable_product_editing = $request->session()->get('business.enable_editing_product_from_purchase');
        $query = Transaction::where('business_id', $business_id)->where('type', 'purchase_order');
        if (! auth()->user()->can('purchase_order.view_all') && auth()->user()->can('purchase_order.view_own')) {
            $query->where('created_by', $request->session()->get('user.id'));
        }
        $transaction = $query->findOrFail($id);

        $request->validate([
            'document' => 'file|max:'.(config('constants.document_size_limit') / 1000),
            'investors' => 'nullable|array',
            'investors.*.investor_id' => 'nullable|integer|exists:investors,id',
            'investors.*.amount' => 'nullable|string|max:50',
            'shipping_line_ids' => 'nullable|array',
            'shipping_line_ids.*' => ['integer', Rule::exists('shipping_lines', 'id')->where('business_id', $business_id)],
        ]);

        try {
            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

            $update_data = $request->only(['ref_no', 'contact_id',
                'transaction_date', 'total_before_tax',
                'discount_type', 'discount_amount', 'tax_id',
                'tax_amount', 'shipping_details',
                'shipping_charges', 'final_total',
                'additional_notes', 'exchange_rate', 'pay_term_number', 'pay_term_type', 'shipping_address', 'shipping_status', 'delivered_to', 'delivery_date', 'purchase_requisition_ids',
                'tracking_number', 'custom_field_1', 'custom_field_2', 'custom_field_3', 'custom_field_4', 'supplier_note']);

            $shipping_line_ids = array_values(array_unique(array_map('intval', (array) $request->input('shipping_line_ids', []))));
            $update_data['shipping_line_ids'] = $shipping_line_ids ?: null;
            $update_data['shipping_line_id'] = $shipping_line_ids[0] ?? null;

            $purchase_investors = collect($request->input('investors', []))
                ->filter(fn ($row) => ! empty($row['investor_id']))
                ->map(fn ($row) => [
                    'investor_id' => (int) $row['investor_id'],
                    'amount' => $this->productUtil->num_uf($row['amount'] ?? 0, $currency_details),
                ])->values();
            $update_data['investor_id'] = $purchase_investors->first()['investor_id'] ?? null;

            $update_data['shipping_custom_field_1'] = $request->has('shipping_custom_field_1') ? $request->input('shipping_custom_field_1') : null;
            $update_data['shipping_custom_field_2'] = $request->has('shipping_custom_field_2') ? $request->input('shipping_custom_field_2') : null;
            $update_data['shipping_custom_field_3'] = $request->has('shipping_custom_field_3') ? $request->input('shipping_custom_field_3') : null;
            $update_data['shipping_custom_field_4'] = $request->has('shipping_custom_field_4') ? $request->input('shipping_custom_field_4') : null;
            $update_data['shipping_custom_field_5'] = $request->has('shipping_custom_field_5') ? $request->input('shipping_custom_field_5') : null;

            $exchange_rate = $update_data['exchange_rate'];

            //Reverse exchage rate and save
            //$update_data['exchange_rate'] = number_format(1 / $update_data['exchange_rate'], 2);

            $update_data['transaction_date'] = $this->productUtil->uf_date($update_data['transaction_date'], true);
            $update_data['delivery_date'] = ! empty($update_data['delivery_date']) ? $this->productUtil->uf_date($update_data['delivery_date'], true) : null;

            //unformat input values
            $update_data['total_before_tax'] = $this->productUtil->num_uf($update_data['total_before_tax'], $currency_details) * $exchange_rate;

            // If discount type is fixed them multiply by exchange rate, else don't
            if ($update_data['discount_type'] == 'fixed') {
                $update_data['discount_amount'] = $this->productUtil->num_uf($update_data['discount_amount'], $currency_details) * $exchange_rate;
            } elseif ($update_data['discount_type'] == 'percentage') {
                $update_data['discount_amount'] = $this->productUtil->num_uf($update_data['discount_amount'], $currency_details);
            } else {
                $update_data['discount_amount'] = 0;
            }

            $update_data['tax_amount'] = $this->productUtil->num_uf($update_data['tax_amount'], $currency_details) * $exchange_rate;
            $update_data['shipping_charges'] = $this->productUtil->num_uf($update_data['shipping_charges'], $currency_details) * $exchange_rate;
            $update_data['final_total'] = $this->productUtil->num_uf($update_data['final_total'], $currency_details) * $exchange_rate;
            //unformat input values ends

            $update_data['additional_expense_key_1'] = $request->input('additional_expense_key_1');
            $update_data['additional_expense_key_2'] = $request->input('additional_expense_key_2');
            $update_data['additional_expense_key_3'] = $request->input('additional_expense_key_3');
            $update_data['additional_expense_key_4'] = $request->input('additional_expense_key_4');

            $update_data['additional_expense_value_1'] = $request->input('additional_expense_value_1') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_1'), $currency_details) * $exchange_rate : 0;
            $update_data['additional_expense_value_2'] = $request->input('additional_expense_value_2') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_2'), $currency_details) * $exchange_rate : 0;
            $update_data['additional_expense_value_3'] = $request->input('additional_expense_value_3') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_3'), $currency_details) * $exchange_rate : 0;
            $update_data['additional_expense_value_4'] = $request->input('additional_expense_value_4') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_4'), $currency_details) * $exchange_rate : 0;

            //upload document
            $document_name = $this->transactionUtil->uploadFile($request, 'document', 'documents');
            if (! empty($document_name)) {
                $update_data['document'] = $document_name;
            }

            $transaction_before = $transaction->replicate();

            $purchase_requisition_ids = $transaction->purchase_requisition_ids ?? [];

            DB::beginTransaction();

            //update transaction
            $transaction->update($update_data);
            $transaction->purchase_investors()->delete();
            foreach ($purchase_investors as $row) {
                $transaction->purchase_investors()->create($row + ['business_id' => $business_id]);
            }

            Media::uploadMedia($business_id, $transaction, $request, 'shipping_documents', false, 'shipping_document');

            $purchases = $request->input('purchases');

            $delete_purchase_lines = $this->productUtil->createOrUpdatePurchaseLines($transaction, $purchases, $currency_details, $enable_product_editing);

            $this->transactionUtil->updatePurchaseOrderStatus([$transaction->id]);

            $new_purchase_requisition_ids = $transaction->purchase_requisition_ids ?? [];
            $purchase_requisition_ids = array_merge($purchase_requisition_ids, $new_purchase_requisition_ids);
            if (! empty($purchase_requisition_ids)) {
                $this->transactionUtil->updatePurchaseOrderStatus($purchase_requisition_ids);
            }

            $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);

            DB::commit();

            $output = ['success' => 1,
                'msg' => __('purchase.purchase_update_success'),
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => 0,
                'msg' => $e->getMessage(),
            ];

            return back()->with('status', $output);
        }

        return redirect()->action([\App\Http\Controllers\PurchaseOrderController::class, 'index'])->with('status', $output);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (! auth()->user()->can('purchase_order.delete')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            if (request()->ajax()) {
                $business_id = request()->session()->get('user.business_id');

                $transaction = Transaction::where('business_id', $business_id)
                                ->where('type', 'purchase_order')
                                ->with('purchase_lines')
                                ->findOrFail($id);

                //unset purchase_order_line_id if set
                PurchaseLine::whereIn('purchase_order_line_id', $transaction->purchase_lines->pluck('id'))
                        ->update(['purchase_order_line_id' => null]);

                $log_properities = [
                    'id' => $transaction->id,
                    'ref_no' => $transaction->ref_no,
                ];
                $this->transactionUtil->activityLog($transaction, 'po_deleted', null, $log_properities);

                $transaction->delete();

                $output = ['success' => true,
                    'msg' => __('lang_v1.purchase_order_delete_success'),
                ];
            }
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => false,
                'msg' => $e->getMessage(),
            ];
        }

        return $output;
    }

    public function getPurchaseOrders($contact_id)
    {
        $business_id = request()->session()->get('user.business_id');

        $purchase_orders = Transaction::where('business_id', $business_id)
                        ->where('type', 'purchase_order')
                        ->whereIn('status', ['pending', 'partial', 'ordered'])
                        ->where('contact_id', $contact_id)
                        ->select('ref_no as text', 'id')
                        ->get();

        return $purchase_orders;
    }

    protected function addLinkedSalesOrderExists($builder, $method, $ownSalesOrdersOnly, $businessId, $userId)
    {
        $builder->{$method}(function ($linked) use ($ownSalesOrdersOnly, $businessId, $userId) {
            $linked->select(DB::raw(1))
                ->from('purchase_lines as linked_purchase_lines')
                ->join('transaction_sell_lines as linked_sales_order_lines', 'linked_sales_order_lines.id', '=', 'linked_purchase_lines.sales_order_line_id')
                ->join('transactions as linked_sales_orders', 'linked_sales_orders.id', '=', 'linked_sales_order_lines.transaction_id')
                ->whereColumn('linked_purchase_lines.transaction_id', 'transactions.id')
                ->where('linked_sales_orders.business_id', $businessId)
                ->where('linked_sales_orders.type', 'sales_order');
            if ($ownSalesOrdersOnly) {
                $linked->where('linked_sales_orders.created_by', $userId);
            }
        });
    }

    /**
     * download pdf for given purchase order
     */
    public function downloadPdf($id)
    {
        $business_id = request()->session()->get('user.business_id');

        $purchase = Transaction::where('business_id', $business_id)
            ->where('type', 'purchase_order')
            ->where('id', $id)
            ->with(
                'contact',
                'purchase_lines',
                'purchase_lines.product',
                'purchase_lines.product.brand',
                'purchase_lines.product.category',
                'purchase_lines.variations',
                'purchase_lines.variations.product_variation',
                'location',
                'payment_lines'
            )
            ->firstOrFail();

        $canViewPurchaseOrder = auth()->user()->can('purchase_order.view_all')
            || (auth()->user()->can('purchase_order.view_own')
                && (int) $purchase->created_by === (int) request()->session()->get('user.id'));
        if (! $canViewPurchaseOrder) {
            $salesOrderLineIds = $purchase->purchase_lines->pluck('sales_order_line_id')->filter()->unique()->values();
            if ($salesOrderLineIds->isNotEmpty()) {
                $linkedSalesOrders = Transaction::where('business_id', $business_id)
                    ->where('type', 'sales_order')
                    ->whereHas('sell_lines', function ($salesLines) use ($salesOrderLineIds) {
                        $salesLines->whereIn('transaction_sell_lines.id', $salesOrderLineIds->all());
                    });
                $canViewViaSalesOrder = auth()->user()->can('so.view_all')
                    ? (clone $linkedSalesOrders)->exists()
                    : (auth()->user()->can('so.view_own') && (clone $linkedSalesOrders)
                        ->where('created_by', request()->session()->get('user.id'))->exists());
                $canViewOwnCreatedPurchaseOrder = auth()->user()->can('so.create')
                    && (int) $purchase->created_by === (int) request()->session()->get('user.id')
                    && (clone $linkedSalesOrders)->exists();
                $canViewPurchaseOrder = $canViewViaSalesOrder || $canViewOwnCreatedPurchaseOrder;
            }
        }
        abort_unless($canViewPurchaseOrder, 403, 'You do not have access to this Purchase Order.');

        $taxes = TaxRate::where('business_id', $business_id)
                                ->get();

        $location_details = BusinessLocation::find($purchase->location_id);
        $invoice_layout = $this->businessUtil->invoiceLayout($business_id, $location_details->invoice_layout_id);

        //Logo
        $logo = $invoice_layout->show_logo != 0 && ! empty($invoice_layout->logo) && file_exists(public_path('uploads/invoice_logos/'.$invoice_layout->logo)) ? asset('uploads/invoice_logos/'.$invoice_layout->logo) : false;

        $word_format = $invoice_layout->common_settings['num_to_word_format'] ? $invoice_layout->common_settings['num_to_word_format'] : 'international';
        $total_in_words = $this->transactionUtil->numToWord($purchase->final_total, null, $word_format);

        $custom_labels = json_decode(session('business.custom_labels'), true);

        $last_purchase = Transaction::where('purchase_order_ids', 'like', '%"'.$purchase->id.'"%')->orderBy('transaction_date', 'desc')->first();
        //Generate pdf
        $body = view('purchase_order.receipts.download_pdf')
                    ->with(compact('purchase', 'invoice_layout', 'location_details', 'logo', 'total_in_words', 'custom_labels', 'taxes', 'last_purchase'))
                    ->render();

        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'),
            'mode' => 'utf-8',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoVietnamese' => true,
            'autoArabic' => true,
            'margin_top' => 8,
            'margin_bottom' => 8,
            'format' => 'A4',
        ]);

        $mpdf->useSubstitutions = true;
        $mpdf->SetWatermarkText($purchase->business->name, 0.1);
        $mpdf->showWatermarkText = true;
        $mpdf->SetTitle('PO-'.$purchase->ref_no.'.pdf');
        $mpdf->WriteHTML($body);
        $mpdf->Output('PO-'.$purchase->ref_no.'.pdf', 'I');
    }

    /**
     * get required resources
     *
     * to edit purchase order status
     *
     * @return \Illuminate\Http\Response
     */
    public function getEditPurchaseOrderStatus(Request $request, $id)
    {
        $is_admin = $this->businessUtil->is_admin(auth()->user());
        if (! $is_admin) {
            abort(403, 'Unauthorized action.');
        }

        if ($request->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $transaction = Transaction::where('business_id', $business_id)
                                ->findOrFail($id);

            $status = $transaction->status;
            $statuses = $this->purchaseOrderStatuses;

            return view('purchase_order.edit_status_modal')
                ->with(compact('id', 'status', 'statuses'));
        }
    }

    /**
     * updare purchase order status
     *
     * @return \Illuminate\Http\Response
     */
    public function postEditPurchaseOrderStatus(Request $request, $id)
    {
        $is_admin = $this->businessUtil->is_admin(auth()->user());
        if (! $is_admin) {
            abort(403, 'Unauthorized action.');
        }

        if ($request->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');
                $transaction = Transaction::where('business_id', $business_id)
                                ->findOrFail($id);

                $transaction_before = $transaction->replicate();

                $transaction->status = $request->input('status');
                $transaction->save();

                $activity_property = ['from' => $transaction_before->status, 'to' => $request->input('status')];
                $this->transactionUtil->activityLog($transaction, 'status_updated', $transaction_before, $activity_property);

                $output = [
                    'success' => 1,
                    'msg' => trans('lang_v1.success'),
                ];
            } catch (\Exception $e) {
                \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
                $output = [
                    'success' => 0,
                    'msg' => trans('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }
}
