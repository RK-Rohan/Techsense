<?php

namespace App\Http\Controllers;

use App\AccountTransaction;
use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\CustomerGroup;
use App\DataTables\PurchaseDataTable;
use App\Models\Investor;
use App\Product;
use App\PurchaseLine;
use App\ShippingLine;
use App\TaxRate;
use App\Transaction;
use App\TransactionSellLine;
use App\User;
use App\Utils\BusinessUtil;
use App\Utils\ModuleUtil;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use App\Variation;
use Excel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use App\Events\PurchaseCreatedOrModified;

class PurchaseController extends Controller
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

        $this->dummyPaymentLine = ['method' => 'cash', 'amount' => 0, 'note' => '', 'card_transaction_number' => '', 'card_number' => '', 'card_type' => '', 'card_holder_name' => '', 'card_month' => '', 'card_year' => '', 'card_security' => '', 'cheque_number' => '', 'bank_account_number' => '',
            'is_return' => 0, 'transaction_no' => '', ];
    }

    protected function syncShippingAllocations(Transaction $transaction, Request $request, $currencyDetails)
    {
        $selected = array_values(array_unique(array_filter((array) $request->input('shipping_line_ids'), 'is_numeric')));
        $requested = (array) $request->input('shipping_allocations', []);
        $paidByCarrier = \App\Models\PurchaseShippingPayment::where('transaction_id', $transaction->id)
            ->selectRaw('shipping_line_id, SUM(amount) as paid')->groupBy('shipping_line_id')->pluck('paid', 'shipping_line_id');

        $shippingTotal = round((float) $transaction->shipping_charges, 4);
        if ($shippingTotal <= 0 || empty($selected)) {
            if ((float) $paidByCarrier->sum() > 0) {
                throw new \DomainException('Reverse existing shipping payments before removing the carrier allocation.');
            }
            DB::table('purchase_shipping_allocations')->where('transaction_id', $transaction->id)->delete();
            return;
        }

        $selected = ShippingLine::where('business_id', $transaction->business_id)->whereIn('id', $selected)->pluck('id')->map(function ($id) {
            return (string) $id;
        })->all();
        if (empty($selected)) {
            throw new \DomainException('Select a valid shipping company for the shipping charge.');
        }

        $allocations = [];
        foreach ($selected as $shippingLineId) {
            $raw = $requested[$shippingLineId] ?? null;
            if ($raw === null && count($selected) === 1) {
                $amount = $shippingTotal;
            } else {
                $amount = round((float) $this->productUtil->num_uf($raw ?: 0, $currencyDetails) * (float) $transaction->exchange_rate, 4);
            }
            if ($amount < 0) {
                throw new \DomainException('Carrier shipping allocations cannot be negative.');
            }
            $allocations[$shippingLineId] = $amount;
        }

        if (abs(array_sum($allocations) - $shippingTotal) > 0.01) {
            throw new \DomainException('Carrier shipping allocations must equal the purchase shipping charge.');
        }
        foreach ($paidByCarrier as $shippingLineId => $paid) {
            if (! isset($allocations[(string) $shippingLineId]) || $allocations[(string) $shippingLineId] + 0.01 < (float) $paid) {
                throw new \DomainException('Reverse shipping payments before reducing or removing that carrier allocation.');
            }
        }

        DB::table('purchase_shipping_allocations')->where('transaction_id', $transaction->id)->delete();

        foreach ($allocations as $shippingLineId => $amount) {
            if ($amount > 0) {
                DB::table('purchase_shipping_allocations')->insert([
                    'transaction_id' => $transaction->id,
                    'shipping_line_id' => $shippingLineId,
                    'amount' => $amount,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (! auth()->user()->can('purchase.view') && ! auth()->user()->can('purchase.create') && ! auth()->user()->can('view_own_purchase')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = request()->session()->get('user.business_id');
        if (request()->ajax()) {
            $purchases = $this->transactionUtil->getListPurchases($business_id);
            $purchases->selectRaw(<<<'SQL'
                (SELECT GROUP_CONCAT(DISTINCT so.invoice_no ORDER BY so.invoice_no SEPARATOR ', ')
                 FROM purchase_lines AS receipt_line
                 LEFT JOIN sales_order_receipt_allocations AS allocation
                   ON allocation.purchase_receipt_line_id = receipt_line.id
                   AND allocation.business_id = transactions.business_id
                 LEFT JOIN purchase_lines AS order_line ON order_line.id = receipt_line.purchase_order_line_id
                 LEFT JOIN transaction_sell_lines AS so_line ON so_line.id = order_line.sales_order_line_id
                 JOIN transactions AS so ON so.id = COALESCE(allocation.sales_order_id, so_line.transaction_id)
                   AND so.business_id = transactions.business_id AND so.type = 'sales_order'
                 WHERE receipt_line.transaction_id = transactions.id) AS sales_order_number
                SQL);

            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $purchases->whereIn('transactions.location_id', $permitted_locations);
            }

            $supplier_ids = array_values(array_filter((array) request()->supplier_id));
            if (! empty($supplier_ids)) {
                $purchases->whereIn('contacts.id', $supplier_ids);
            }
            if (! empty(request()->location_id)) {
                $purchases->where('transactions.location_id', request()->location_id);
            }
            $payment_statuses = array_values(array_filter((array) request()->input('payment_status')));
            if (! empty($payment_statuses)) {
                $has_overdue = in_array('overdue', $payment_statuses);
                $plain_statuses = array_values(array_diff($payment_statuses, ['overdue']));
                $purchases->where(function ($query) use ($plain_statuses, $has_overdue) {
                    if (! empty($plain_statuses)) {
                        $query->orWhereIn('transactions.payment_status', $plain_statuses);
                    }
                    if ($has_overdue) {
                        $query->orWhere(function ($overdue) {
                            $overdue->whereIn('transactions.payment_status', ['due', 'partial'])
                                ->whereNotNull('transactions.pay_term_number')
                                ->whereNotNull('transactions.pay_term_type')
                                ->whereRaw("IF(transactions.pay_term_type='days', DATE_ADD(transactions.transaction_date, INTERVAL transactions.pay_term_number DAY) < CURDATE(), DATE_ADD(transactions.transaction_date, INTERVAL transactions.pay_term_number MONTH) < CURDATE())");
                        });
                    }
                });
            }

            $statuses = array_values(array_filter((array) request()->status));
            if (! empty($statuses)) {
                $purchases->whereIn('transactions.status', $statuses);
            }

            if (! empty(request()->start_date) && ! empty(request()->end_date)) {
                $start = request()->start_date;
                $end = request()->end_date;
                $purchases->whereDate('transactions.transaction_date', '>=', $start)
                            ->whereDate('transactions.transaction_date', '<=', $end);
            }

            if (! auth()->user()->can('purchase.view') && auth()->user()->can('view_own_purchase')) {
                $purchases->where('transactions.created_by', request()->session()->get('user.id'));
            }

            $shipping_statuses = $this->transactionUtil->shipping_statuses();

            return (new PurchaseDataTable($purchases))
                ->filterColumn('sales_order_number', function ($query, $keyword) {
                    $query->whereExists(function ($sales_order_query) use ($keyword) {
                        $sales_order_query->selectRaw('1')
                            ->from('purchase_lines AS receipt_line')
                            ->leftJoin('sales_order_receipt_allocations AS allocation', function ($join) {
                                $join->on('allocation.purchase_receipt_line_id', '=', 'receipt_line.id')
                                    ->whereColumn('allocation.business_id', 'transactions.business_id');
                            })
                            ->leftJoin('purchase_lines AS order_line', 'order_line.id', '=', 'receipt_line.purchase_order_line_id')
                            ->leftJoin('transaction_sell_lines AS so_line', 'so_line.id', '=', 'order_line.sales_order_line_id')
                            ->join('transactions AS so', function ($join) {
                                $join->on('so.id', '=', DB::raw('COALESCE(allocation.sales_order_id, so_line.transaction_id)'))
                                    ->whereColumn('so.business_id', 'transactions.business_id')
                                    ->where('so.type', 'sales_order');
                            })
                            ->whereColumn('receipt_line.transaction_id', 'transactions.id')
                            ->where('so.invoice_no', 'LIKE', '%'.$keyword.'%');
                    });
                })
                ->addColumn('action', function ($row) {
                    $html = '<div class="btn-group">
                            <button type="button" class="btn btn-info dropdown-toggle btn-xs" 
                                data-toggle="dropdown" aria-expanded="false">'.
                                __('messages.actions').
                                '<span class="caret"></span><span class="sr-only">Toggle Dropdown
                                </span>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-left" role="menu">';
                    if (auth()->user()->can('purchase.view')) {
                        $html .= '<li><a href="#" data-href="'.action([\App\Http\Controllers\PurchaseController::class, 'show'], [$row->id]).'" class="btn-modal" data-container=".view_modal"><i class="fas fa-eye" aria-hidden="true"></i>'.__('messages.view').'</a></li>';
                    }
                    if (auth()->user()->can('purchase.view')) {
                        $html .= '<li><a href="#" class="print-invoice" data-href="'.action([\App\Http\Controllers\PurchaseController::class, 'printInvoice'], [$row->id]).'"><i class="fas fa-print" aria-hidden="true"></i>'.__('messages.print').'</a></li>';
                    }
                    if (auth()->user()->can('purchase.update')) {
                        $html .= '<li><a href="'.action([\App\Http\Controllers\PurchaseController::class, 'edit'], [$row->id]).'"><i class="fas fa-edit"></i>'.__('messages.edit').'</a></li>';
                    }
                    if (auth()->user()->can('purchase.delete')) {
                        $html .= '<li><a href="'.action([\App\Http\Controllers\PurchaseController::class, 'destroy'], [$row->id]).'" class="delete-purchase"><i class="fas fa-trash"></i>'.__('messages.delete').'</a></li>';
                    }

                    $html .= '<li><a href="'.action([\App\Http\Controllers\LabelsController::class, 'show']).'?purchase_id='.$row->id.'" data-toggle="tooltip" title="'.__('lang_v1.label_help').'"><i class="fas fa-barcode"></i>'.__('barcode.labels').'</a></li>';

                    if (auth()->user()->can('purchase.view') && ! empty($row->document)) {
                        $document_name = ! empty(explode('_', $row->document, 2)[1]) ? explode('_', $row->document, 2)[1] : $row->document;
                        $html .= '<li><a href="'.url('uploads/documents/'.$row->document).'" download="'.$document_name.'"><i class="fas fa-download" aria-hidden="true"></i>'.__('purchase.download_document').'</a></li>';
                        if (isFileImage($document_name)) {
                            $html .= '<li><a href="#" data-href="'.url('uploads/documents/'.$row->document).'" class="view_uploaded_document"><i class="fas fa-image" aria-hidden="true"></i>'.__('lang_v1.view_document').'</a></li>';
                        }
                    }

                    if (auth()->user()->can('purchase.payments') ||
                        auth()->user()->can('edit_purchase_payment') ||
                        auth()->user()->can('delete_purchase_payment')) {
                        $html .= '<li class="divider"></li>';
                        if ($row->payment_status != 'paid') {
                            $html .= '<li><a href="'.action([\App\Http\Controllers\TransactionPaymentController::class, 'addPayment'], [$row->id]).'" class="add_payment_modal"><i class="fas fa-money-bill-alt" aria-hidden="true"></i>'.__('purchase.add_payment').'</a></li>';
                        }

                        $html .= '<li><a href="'.action([\App\Http\Controllers\TransactionPaymentController::class, 'show'], [$row->id]).
                        '" class="view_payment_modal"><i class="fas fa-money-bill-alt" aria-hidden="true" ></i>'.__('purchase.view_payments').'</a></li>';
                    }

                    if (auth()->user()->can('purchase.update')) {
                        $html .= '<li><a href="'.action([\App\Http\Controllers\PurchaseReturnController::class, 'add'], [$row->id]).
                        '"><i class="fas fa-undo" aria-hidden="true" ></i>'.__('lang_v1.purchase_return').'</a></li>';
                    }

                    if (auth()->user()->can('purchase.update') || auth()->user()->can('purchase.update_status')) {
                        $html .= '<li><a href="#" data-purchase_id="'.$row->id.
                        '" data-status="'.$row->status.'" class="update_status"><i class="fas fa-edit" aria-hidden="true" ></i>'.__('lang_v1.update_status').'</a></li>';
                    }

                    if ($row->status == 'ordered') {
                        $html .= '<li><a href="#" data-href="'.action([\App\Http\Controllers\NotificationController::class, 'getTemplate'], ['transaction_id' => $row->id, 'template_for' => 'new_order']).'" class="btn-modal" data-container=".view_modal"><i class="fas fa-envelope" aria-hidden="true"></i> '.__('lang_v1.new_order_notification').'</a></li>';
                    } elseif ($row->status == 'received') {
                        $html .= '<li><a href="#" data-href="'.action([\App\Http\Controllers\NotificationController::class, 'getTemplate'], ['transaction_id' => $row->id, 'template_for' => 'items_received']).'" class="btn-modal" data-container=".view_modal"><i class="fas fa-envelope" aria-hidden="true"></i> '.__('lang_v1.item_received_notification').'</a></li>';
                    } elseif ($row->status == 'pending') {
                        $html .= '<li><a href="#" data-href="'.action([\App\Http\Controllers\NotificationController::class, 'getTemplate'], ['transaction_id' => $row->id, 'template_for' => 'items_pending']).'" class="btn-modal" data-container=".view_modal"><i class="fas fa-envelope" aria-hidden="true"></i> '.__('lang_v1.item_pending_notification').'</a></li>';
                    }

                    $html .= '</ul></div>';

                    return $html;
                })
                ->removeColumn('id')
                ->editColumn('ref_no', function ($row) {
                    return ! empty($row->return_exists) ? $row->ref_no.' <small class="label bg-red label-round no-print" title="'.__('lang_v1.some_qty_returned').'"><i class="fas fa-undo"></i></small>' : $row->ref_no;
                })
                ->editColumn(
                    'final_total',
                    '<span class="final_total" data-orig-value="{{$final_total}}">@format_currency($final_total)</span>'
                )
                ->editColumn('transaction_date', function ($row) {
                    return $this->transactionUtil->format_date($row->transaction_date);
                })
                ->addColumn('transaction_time', function ($row) {
                    return \Carbon\Carbon::parse($row->transaction_date)->format('h:i A');
                })
                ->editColumn('name', '@if(!empty($supplier_business_name)) {{$supplier_business_name}}, <br> @endif {{$name}}')
                ->editColumn('supplier_note', function ($row) {
                    return nl2br(e($row->supplier_note));
                })
                ->editColumn(
                    'status',
                    '<a href="#" @if(auth()->user()->can("purchase.update") || auth()->user()->can("purchase.update_status")) class="update_status no-print" data-purchase_id="{{$id}}" data-status="{{$status}}" @endif><span class="label @transaction_status($status) status-label" data-status-name="{{__(\'lang_v1.\' . $status)}}" data-orig-value="{{$status}}">{{__(\'lang_v1.\' . $status)}}
                        </span></a>'
                )
                ->editColumn(
                    'payment_status',
                    function ($row) {
                        $payment_status = Transaction::getPaymentStatus($row);

                        return (string) view('sell.partials.payment_status', ['payment_status' => $payment_status, 'id' => $row->id, 'for_purchase' => true]);
                    }
                )
                ->addColumn('payment_due', function ($row) {
                    $due = $row->final_total - $row->amount_paid;
                    $due_html = '<strong>'.__('lang_v1.purchase').':</strong> <span class="payment_due" data-orig-value="'.$due.'">'.$this->transactionUtil->num_f($due, true).'</span>';

                    if (! empty($row->return_exists)) {
                        $return_due = $row->amount_return - $row->return_paid;
                        $due_html .= '<br><strong>'.__('lang_v1.purchase_return').':</strong> <a href="'.action([\App\Http\Controllers\TransactionPaymentController::class, 'show'], [$row->return_transaction_id]).'" class="view_purchase_return_payment_modal"><span class="purchase_return" data-orig-value="'.$return_due.'">'.$this->transactionUtil->num_f($return_due, true).'</span></a>';
                    }

                    return $due_html;
                })
                ->addColumn('investor_name', function ($row) {
                    if ($row->investor_names === null) {
                        return e($row->legacy_investor_name);
                    }

                    return collect(explode('||', $row->investor_names))->map(function ($name) {
                        return e($name);
                    })->implode('<br>');
                })
                ->addColumn('investor_amount', function ($row) {
                    if ($row->investor_amounts === null) {
                        return '';
                    }

                    return collect(explode('||', $row->investor_amounts))->map(function ($amount) {
                        return $this->transactionUtil->num_f($amount, true);
                    })->implode('<br>');
                })
                ->editColumn('shipping_line', '{{$shipping_line}}')
                ->editColumn('client_po_amount', function ($row) {
                    return $row->client_po_amount === null ? '' : $this->transactionUtil->num_f($row->client_po_amount, true);
                })
                ->editColumn('tracking_number', '{{$tracking_number}}')
                ->editColumn('shipping_status', function ($row) use ($shipping_statuses) {
                    return e($shipping_statuses[$row->shipping_status] ?? $row->shipping_status);
                })
                ->setRowAttr([
                    'data-href' => function ($row) {
                        if (auth()->user()->can('purchase.view')) {
                            return  action([\App\Http\Controllers\PurchaseController::class, 'show'], [$row->id]);
                        } else {
                            return '';
                        }
                    }, ])
                ->rawColumns(['final_total', 'action', 'payment_due', 'payment_status', 'status', 'ref_no', 'name', 'supplier_note', 'investor_name', 'investor_amount'])
                ->make(true);
        }

        $business_locations = BusinessLocation::forDropdown($business_id);
        $suppliers = Contact::suppliersDropdown($business_id, false);
        $orderStatuses = $this->productUtil->orderStatuses();

        return view('purchase.index')
            ->with(compact('business_locations', 'suppliers', 'orderStatuses'));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        if (! auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        //Check if subscribed or not
        if (! $this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse();
        }

        $taxes = TaxRate::where('business_id', $business_id)
                        ->ExcludeForTaxGroup()
                        ->get();
        $orderStatuses = $this->productUtil->orderStatuses();
        $business_locations = BusinessLocation::forDropdown($business_id, false, true);
        $bl_attributes = $business_locations['attributes'];
        $business_locations = $business_locations['locations'];

        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

        $default_purchase_status = null;
        if (request()->session()->get('business.enable_purchase_status') != 1) {
            $default_purchase_status = 'received';
        }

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

        $payment_line = $this->dummyPaymentLine;
        $payment_types = $this->productUtil->payment_types(null, true, $business_id);

        //Accounts
        $accounts = $this->moduleUtil->accountsDropdown($business_id, true);

        $common_settings = ! empty(session('business.common_settings')) ? session('business.common_settings') : [];

        //Extra shipping and sourcing details captured on the purchase form.
        $quotations = $this->quotationsDropdown($business_id);
        $shipping_statuses = $this->transactionUtil->shipping_statuses();
        $shipping_lines = ShippingLine::forDropdown($business_id);
        $shipping_allocations = [];
        $investors = Investor::orderBy('name')->pluck('name', 'id');

        // Load only outstanding PO quantities when receiving from PO details.
        $selected_purchase_order = null;
        $purchase_order_lines_html = '';
        $selected_supplier_options = [];
        $selected_purchase_order_options = [];
        $purchase_order_location_id = null;
        $selected_sales_order = null;
        if (request()->filled('purchase_order_id') && ! empty($common_settings['enable_purchase_order'])) {
            $selected_purchase_order = Transaction::where('business_id', $business_id)
                ->where('type', 'purchase_order')
                ->whereIn('status', ['pending', 'ordered', 'partial'])
                ->with(['contact', 'purchase_lines', 'purchase_lines.variations', 'purchase_lines.product', 'purchase_lines.product.unit', 'purchase_lines.variations.product_variation'])
                ->findOrFail(request()->input('purchase_order_id'));

            //A purchase created from the PO's receive action records received stock.
            $default_purchase_status = 'received';

            $selected_supplier_options = Contact::suppliersDropdown($business_id, false)->only([$selected_purchase_order->contact_id]);
            $selected_purchase_order_options = [$selected_purchase_order->id => $selected_purchase_order->ref_no];
            $purchase_order_location_id = $selected_purchase_order->location_id;
            $sales_order_line_id = PurchaseLine::where('transaction_id', $selected_purchase_order->id)
                ->whereNotNull('sales_order_line_id')
                ->value('sales_order_line_id');
            if ($sales_order_line_id) {
                $sales_order_line = TransactionSellLine::with('transaction.contact')->find($sales_order_line_id);
                if ($sales_order_line && $sales_order_line->transaction && $sales_order_line->transaction->type === 'sales_order') {
                    $selected_sales_order = $sales_order_line->transaction;
                }
            }
            $sub_units_array = [];
            foreach ($selected_purchase_order->purchase_lines as $purchase_order_line) {
                $sub_units_array[$purchase_order_line->id] = $this->productUtil->getSubUnits(
                    $business_id, $purchase_order_line->product->unit->id, false, $purchase_order_line->product_id
                );
            }
            $hide_tax = session('business.enable_inline_tax') == 1 ? '' : 'hide';
            $row_count = 0;
            $purchase_order = $selected_purchase_order;
            $purchase_order_lines_html = view('purchase.partials.purchase_order_lines')->with(compact(
                'purchase_order', 'taxes', 'hide_tax', 'currency_details', 'row_count', 'sub_units_array'
            ))->render();
        }

        return view('purchase.create')
            ->with(compact('taxes', 'orderStatuses', 'business_locations', 'currency_details', 'default_purchase_status', 'customer_groups', 'types', 'shortcuts', 'payment_line', 'payment_types', 'accounts', 'bl_attributes', 'common_settings', 'quotations', 'shipping_statuses', 'shipping_lines', 'shipping_allocations', 'investors', 'selected_purchase_order', 'selected_sales_order', 'purchase_order_lines_html', 'selected_supplier_options', 'selected_purchase_order_options', 'purchase_order_location_id'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function store(Request $request)
    {
        if (! auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');

            //Check if subscribed or not
            if (! $this->moduleUtil->isSubscribed($business_id)) {
                return $this->moduleUtil->expiredResponse(action([\App\Http\Controllers\PurchaseController::class, 'index']));
            }

            $transaction_data = $request->only(['ref_no', 'status', 'contact_id', 'transaction_date', 'total_before_tax', 'location_id', 'discount_type', 'discount_amount', 'tax_id', 'tax_amount', 'shipping_details', 'shipping_charges', 'final_total', 'additional_notes', 'exchange_rate', 'pay_term_number', 'pay_term_type', 'purchase_order_ids']);

            $exchange_rate = $transaction_data['exchange_rate'];

            //Reverse exchange rate and save it.
            //$transaction_data['exchange_rate'] = $transaction_data['exchange_rate'];

            //TODO: Check for "Undefined index: total_before_tax" issue
            //Adding temporary fix by validating
            $request->validate([
                'status' => 'required',
                'contact_id' => 'required',
                'transaction_date' => 'required',
                'total_before_tax' => 'required',
                'location_id' => 'required',
                'final_total' => 'required',
                'document' => 'file|max:'.(config('constants.document_size_limit') / 1000),
                'investors' => 'nullable|array',
                'investors.*.investor_id' => 'nullable|integer|exists:investors,id',
                'investors.*.amount' => 'nullable|string|max:50',
            ]);

            $user_id = $request->session()->get('user.id');
            $enable_product_editing = $request->session()->get('business.enable_editing_product_from_purchase');

            //Update business exchange rate.
            Business::update_business($business_id, ['p_exchange_rate' => ($transaction_data['exchange_rate'])]);

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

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
            $transaction_data['type'] = 'purchase';
            $transaction_data['payment_status'] = 'due';
            $transaction_data['transaction_date'] = $this->productUtil->uf_date($transaction_data['transaction_date'], true);

            //upload document
            $transaction_data['document'] = $this->transactionUtil->uploadFile($request, 'document', 'documents');

            $transaction_data['custom_field_1'] = $request->input('custom_field_1', null);
            $transaction_data['custom_field_2'] = $request->input('custom_field_2', null);
            $transaction_data['custom_field_3'] = $request->input('custom_field_3', null);
            $transaction_data['custom_field_4'] = $request->input('custom_field_4', null);

            $transaction_data['shipping_custom_field_1'] = $request->input('shipping_custom_field_1', null);
            $transaction_data['shipping_custom_field_2'] = $request->input('shipping_custom_field_2', null);
            $transaction_data['shipping_custom_field_3'] = $request->input('shipping_custom_field_3', null);
            $transaction_data['shipping_custom_field_4'] = $request->input('shipping_custom_field_4', null);
            $transaction_data['shipping_custom_field_5'] = $request->input('shipping_custom_field_5', null);

            //Shipping and sourcing details captured on the purchase form.
            $transaction_data['shipping_status'] = $request->input('shipping_status', null);
            $transaction_data['tracking_number'] = $request->input('tracking_number', null);
            $shipping_line_ids = array_values(array_unique(array_filter((array) $request->input('shipping_line_ids'), 'is_numeric')));
            $transaction_data['shipping_line_ids'] = $shipping_line_ids ?: null;
            $transaction_data['shipping_line_id'] = $shipping_line_ids[0] ?? ($request->input('shipping_line_id') ?: null);
            $transaction_data['quotation_id'] = $request->input('quotation_id') ?: null;
            $transaction_data['supplier_note'] = $request->input('supplier_note', null);
            $purchase_investors = $this->purchaseInvestorRows($request, $currency_details);
            //Kept for older reports that read a single investor per purchase.
            $transaction_data['investor_id'] = $purchase_investors[0]['investor_id'] ?? null;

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
                $transaction_data['additional_expense_key_4'] = $request->input('additional_expense_key_4');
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

            foreach ($purchase_investors as $row) {
                $transaction->purchase_investors()->create($row + ['business_id' => $business_id]);
            }

            $purchase_lines = [];
            $purchases = $request->input('purchases');

            $this->productUtil->createOrUpdatePurchaseLines($transaction, $purchases, $currency_details, $enable_product_editing);
            $this->syncShippingAllocations($transaction, $request, $currency_details);
            app(\App\Utils\SalesOrderFulfillmentUtil::class)->allocateReceivedPurchase($transaction->fresh(['purchase_lines.purchase_order_line'] ), $user_id);

            //Add Purchase payments
            $this->transactionUtil->createOrUpdatePaymentLines($transaction, $request->input('payment'));

            //update payment status
            $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);

            if (! empty($transaction->purchase_order_ids)) {
                $this->transactionUtil->updatePurchaseOrderStatus($transaction->purchase_order_ids);
            }

            //Adjust stock over selling if found
            $this->productUtil->adjustStockOverSelling($transaction);

            $this->transactionUtil->activityLog($transaction, 'added');

            PurchaseCreatedOrModified::dispatch($transaction);

            DB::commit();

            $output = ['success' => 1,
                'msg' => __('purchase.purchase_add_success'),
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => 0,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return redirect('purchases')->with('status', $output);
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        // if (!auth()->user()->can('purchase.view')) {
        //     abort(403, 'Unauthorized action.');
        // }

        $business_id = request()->session()->get('user.business_id');
        $taxes = TaxRate::where('business_id', $business_id)
                            ->pluck('name', 'id');
        $purchase = Transaction::where('business_id', $business_id)
                                ->where('id', $id)
                                ->with(
                                    'contact',
                                    'purchase_lines',
                                    'purchase_lines.product',
                                    'purchase_lines.product.unit',
                                    'purchase_lines.product.second_unit',
                                    'purchase_lines.variations',
                                    'purchase_lines.variations.product_variation',
                                    'purchase_lines.sub_unit',
                                    'location',
                                    'payment_lines',
                                    'tax'
                                )
                                ->firstOrFail();

        foreach ($purchase->purchase_lines as $key => $value) {
            if (! empty($value->sub_unit_id)) {
                $formated_purchase_line = $this->productUtil->changePurchaseLineUnit($value, $business_id);
                $purchase->purchase_lines[$key] = $formated_purchase_line;
            }
        }

        $payment_methods = $this->productUtil->payment_types($purchase->location_id, true);
        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

        $purchase_taxes = [];
        if (! empty($purchase->tax)) {
            if ($purchase->tax->is_tax_group) {
                $purchase_taxes = $this->transactionUtil->sumGroupTaxDetails($this->transactionUtil->groupTaxDetails($purchase->tax, $purchase->tax_amount));
            } else {
                $purchase_taxes[$purchase->tax->name] = $purchase->tax_amount;
            }
        }

        //Purchase orders
        $purchase_order_nos = '';
        $purchase_order_dates = '';
        if (! empty($purchase->purchase_order_ids)) {
            $purchase_orders = Transaction::find($purchase->purchase_order_ids);

            $purchase_order_nos = implode(', ', $purchase_orders->pluck('ref_no')->toArray());
            $order_dates = [];
            foreach ($purchase_orders as $purchase_order) {
                $order_dates[] = $this->transactionUtil->format_date($purchase_order->transaction_date, true);
            }
            $purchase_order_dates = implode(', ', $order_dates);
        }

        $activities = Activity::forSubject($purchase)
           ->with(['causer', 'subject'])
           ->latest()
           ->get();

        $receipt_sales_orders = collect();
        if ($purchase->type == 'purchase') {
            $receipt_sales_orders = \App\Models\SalesOrderReceiptAllocation::where('purchase_receipt_id', $purchase->id)
                ->with('salesOrderLine.transaction')->get()->pluck('salesOrderLine.transaction')->filter()->unique('id');
        }

        $statuses = $this->productUtil->orderStatuses();
        $shipping_allocations = DB::table('purchase_shipping_allocations')->where('transaction_id', $purchase->id)->get()->keyBy('shipping_line_id');
        $shipping_payments = \App\Models\PurchaseShippingPayment::with('shippingLine')->where('transaction_id', $purchase->id)->orderBy('paid_on')->get();
        $accounts = $this->moduleUtil->accountsDropdown($business_id, true);

        return view('purchase.show')
                ->with(compact('taxes', 'purchase', 'payment_methods', 'purchase_taxes', 'activities', 'statuses', 'purchase_order_nos', 'purchase_order_dates', 'receipt_sales_orders', 'shipping_allocations', 'shipping_payments', 'accounts', 'currency_details'));
    }

    public function storeShippingPayment(Request $request, $transactionId)
    {
        abort_unless(auth()->user()->can('purchase.payments'), 403);
        $businessId = $request->session()->get('user.business_id');
        $purchase = Transaction::where('business_id', $businessId)->where('type', 'purchase')->findOrFail($transactionId);
        abort_unless($purchase->status === 'received', 422, 'Shipping can be paid after the purchase is received.');

        $data = $request->validate([
            'shipping_line_id' => 'required|integer',
            'amount' => 'required|numeric|gt:0',
            'account_id' => 'nullable|integer',
            'paid_on' => 'required|date',
            'note' => 'nullable|string|max:1000',
        ]);
        $allocation = DB::table('purchase_shipping_allocations')->where('transaction_id', $purchase->id)
            ->where('shipping_line_id', $data['shipping_line_id'])->first();
        abort_unless($allocation, 422, 'This carrier has no shipping allocation on the purchase.');
        if (! empty($data['account_id'])) {
            abort_unless(\App\Account::where('business_id', $businessId)->where('id', $data['account_id'])->exists(), 422, 'Choose a payment account from this business.');
        }

        $currencyDetails = $this->transactionUtil->purchaseCurrencyDetails($businessId);
        $amount = round($this->productUtil->num_uf($data['amount'], $currencyDetails) * (float) $purchase->exchange_rate, 4);
        $alreadyPaid = (float) \App\Models\PurchaseShippingPayment::where('transaction_id', $purchase->id)
            ->where('shipping_line_id', $data['shipping_line_id'])->sum('amount');
        $remaining = (float) $allocation->amount - $alreadyPaid;
        abort_if($amount > $remaining + 0.01, 422, 'Shipping payment exceeds the carrier balance.');

        DB::transaction(function () use ($businessId, $purchase, $data, $amount, $request) {
            \App\Models\PurchaseShippingPayment::create([
                'business_id' => $businessId,
                'transaction_id' => $purchase->id,
                'shipping_line_id' => $data['shipping_line_id'],
                'amount' => $amount,
                'account_id' => $data['account_id'] ?? null,
                'paid_on' => $this->transactionUtil->uf_date($data['paid_on'], true),
                'created_by' => $request->session()->get('user.id'),
                'note' => $data['note'] ?? null,
            ]);
        });

        return redirect()->back()->with('status', ['success' => 1, 'msg' => 'Shipping payment recorded.']);
    }

    public function destroyShippingPayment(Request $request, $id)
    {
        abort_unless(auth()->user()->can('delete_purchase_payment'), 403);
        $payment = \App\Models\PurchaseShippingPayment::where('business_id', $request->session()->get('user.business_id'))->findOrFail($id);
        DB::transaction(function () use ($payment) {
            $payment->delete();
        });

        return redirect()->back()->with('status', ['success' => 1, 'msg' => 'Shipping payment reversed.']);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        if (! auth()->user()->can('purchase.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        //Check if subscribed or not
        if (! $this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse(action([\App\Http\Controllers\PurchaseController::class, 'index']));
        }

        //Check if the transaction can be edited or not.
        $edit_days = request()->session()->get('business.transaction_edit_days');
        if (! $this->transactionUtil->canBeEdited($id, $edit_days)) {
            return back()
                ->with('status', ['success' => 0,
                    'msg' => __('messages.transaction_edit_not_allowed', ['days' => $edit_days]), ]);
        }

        //Check if return exist then not allowed
        if ($this->transactionUtil->isReturnExist($id)) {
            return back()->with('status', ['success' => 0,
                'msg' => __('lang_v1.return_exist'), ]);
        }

        $business = Business::find($business_id);

        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

        $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();
        $purchase = Transaction::where('business_id', $business_id)
                    ->where('id', $id)
                    ->with(
                        'contact',
                        'purchase_lines',
                        'purchase_lines.product',
                        'purchase_lines.product.unit',
                        'purchase_lines.product.second_unit',
                        //'purchase_lines.product.unit.sub_units',
                        'purchase_lines.variations',
                        'purchase_lines.variations.product_variation',
                        'location',
                        'purchase_lines.sub_unit',
                        'purchase_lines.purchase_order_line',
                        'purchase_investors'
                    )
                    ->first();

        foreach ($purchase->purchase_lines as $key => $value) {
            if (! empty($value->sub_unit_id)) {
                $formated_purchase_line = $this->productUtil->changePurchaseLineUnit($value, $business_id);
                $purchase->purchase_lines[$key] = $formated_purchase_line;
            }
        }

        $orderStatuses = $this->productUtil->orderStatuses();

        $business_locations = BusinessLocation::forDropdown($business_id);

        $default_purchase_status = null;
        if (request()->session()->get('business.enable_purchase_status') != 1) {
            $default_purchase_status = 'received';
        }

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

        $common_settings = ! empty(session('business.common_settings')) ? session('business.common_settings') : [];

        $purchase_orders = null;
        if (! empty($common_settings['enable_purchase_order'])) {
            $purchase_orders = Transaction::where('business_id', $business_id)
                                        ->where('type', 'purchase_order')
                                        ->where('contact_id', $purchase->contact_id)
                                        ->where(function ($q) use ($purchase) {
                                            $q->where('status', '!=', 'completed');

                                            if (! empty($purchase->purchase_order_ids)) {
                                                $q->orWhereIn('id', $purchase->purchase_order_ids);
                                            }
                                        })
                                        ->pluck('ref_no', 'id');
        }

        $quotations = $this->quotationsDropdown($business_id, $purchase->quotation_id);
        $shipping_statuses = $this->transactionUtil->shipping_statuses();
        $shipping_lines = ShippingLine::forDropdown($business_id);
        $shipping_allocations = DB::table('purchase_shipping_allocations')->where('transaction_id', $purchase->id)
            ->pluck('amount', 'shipping_line_id')->map(function ($amount) use ($currency_details, $purchase) {
                return $this->productUtil->num_f($amount / max((float) $purchase->exchange_rate, 0.000001), $currency_details);
            })->all();
        $investors = Investor::orderBy('name')->pluck('name', 'id');

        //Purchases saved before multiple investors were supported only carry investor_id.
        $purchase_investors = $purchase->purchase_investors->map(function ($row) {
            return (object) ['investor_id' => $row->investor_id, 'amount' => $this->transactionUtil->num_f($row->amount)];
        });
        if ($purchase_investors->isEmpty() && ! empty($purchase->investor_id)) {
            $purchase_investors = collect([(object) ['investor_id' => $purchase->investor_id, 'amount' => 0]]);
        }

        return view('purchase.edit')
            ->with(compact(
                'taxes',
                'purchase',
                'orderStatuses',
                'business_locations',
                'business',
                'currency_details',
                'default_purchase_status',
                'customer_groups',
                'types',
                'shortcuts',
                'purchase_orders',
                'common_settings',
                'quotations',
                'shipping_statuses',
                'shipping_lines',
                'shipping_allocations',
                'investors',
                'purchase_investors'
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
        if (! auth()->user()->can('purchase.update')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $transaction = Transaction::findOrFail($id);
            if ($transaction->type == 'purchase' && \App\Models\SalesOrderReceiptAllocation::where('purchase_receipt_id', $transaction->id)->exists()) {
                return back()->with('status', ['success' => 0, 'msg' => 'This receipt has Sales Order allocations. Release or reverse those allocations before editing the receipt.']);
            }

            //Validate document size
            $request->validate([
                'document' => 'file|max:'.(config('constants.document_size_limit') / 1000),
                'investors' => 'nullable|array',
                'investors.*.investor_id' => 'nullable|integer|exists:investors,id',
                'investors.*.amount' => 'nullable|string|max:50',
            ]);

            $transaction = Transaction::findOrFail($id);
            $before_status = $transaction->status;
            $business_id = request()->session()->get('user.business_id');
            $enable_product_editing = $request->session()->get('business.enable_editing_product_from_purchase');

            $transaction_before = $transaction->replicate();

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

            $update_data = $request->only(['ref_no', 'status', 'contact_id',
                'transaction_date', 'total_before_tax',
                'discount_type', 'discount_amount', 'tax_id',
                'tax_amount', 'shipping_details',
                'shipping_charges', 'final_total',
                'additional_notes', 'exchange_rate', 'pay_term_number', 'pay_term_type', 'purchase_order_ids', ]);

            $exchange_rate = $update_data['exchange_rate'];

            //Reverse exchage rate and save
            //$update_data['exchange_rate'] = number_format(1 / $update_data['exchange_rate'], 2);

            $update_data['transaction_date'] = $this->productUtil->uf_date($update_data['transaction_date'], true);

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

            $update_data['custom_field_1'] = $request->input('custom_field_1', null);
            $update_data['custom_field_2'] = $request->input('custom_field_2', null);
            $update_data['custom_field_3'] = $request->input('custom_field_3', null);
            $update_data['custom_field_4'] = $request->input('custom_field_4', null);

            $update_data['shipping_custom_field_1'] = $request->input('shipping_custom_field_1', null);
            $update_data['shipping_custom_field_2'] = $request->input('shipping_custom_field_2', null);
            $update_data['shipping_custom_field_3'] = $request->input('shipping_custom_field_3', null);
            $update_data['shipping_custom_field_4'] = $request->input('shipping_custom_field_4', null);
            $update_data['shipping_custom_field_5'] = $request->input('shipping_custom_field_5', null);

            //Shipping and sourcing details captured on the purchase form.
            $update_data['shipping_status'] = $request->input('shipping_status', null);
            $update_data['tracking_number'] = $request->input('tracking_number', null);
            $shipping_line_ids = array_values(array_unique(array_filter((array) $request->input('shipping_line_ids'), 'is_numeric')));
            $update_data['shipping_line_ids'] = $shipping_line_ids ?: null;
            $update_data['shipping_line_id'] = $shipping_line_ids[0] ?? ($request->input('shipping_line_id') ?: null);
            $update_data['quotation_id'] = $request->input('quotation_id') ?: null;
            $update_data['supplier_note'] = $request->input('supplier_note', null);
            $purchase_investors = $this->purchaseInvestorRows($request, $currency_details);
            //Kept for older reports that read a single investor per purchase.
            $update_data['investor_id'] = $purchase_investors[0]['investor_id'] ?? null;

            //upload document
            $document_name = $this->transactionUtil->uploadFile($request, 'document', 'documents');
            if (! empty($document_name)) {
                $update_data['document'] = $document_name;
            }

            $purchase_order_ids = $transaction->purchase_order_ids ?? [];

            $update_data['additional_expense_key_1'] = $request->input('additional_expense_key_1');
            $update_data['additional_expense_key_2'] = $request->input('additional_expense_key_2');
            $update_data['additional_expense_key_3'] = $request->input('additional_expense_key_3');
            $update_data['additional_expense_key_4'] = $request->input('additional_expense_key_4');

            $update_data['additional_expense_value_1'] = $request->input('additional_expense_value_1') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_1'), $currency_details) * $exchange_rate : 0;
            $update_data['additional_expense_value_2'] = $request->input('additional_expense_value_2') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_2'), $currency_details) * $exchange_rate : 0;
            $update_data['additional_expense_value_3'] = $request->input('additional_expense_value_3') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_3'), $currency_details) * $exchange_rate : 0;
            $update_data['additional_expense_value_4'] = $request->input('additional_expense_value_4') != '' ? $this->productUtil->num_uf($request->input('additional_expense_value_4'), $currency_details) * $exchange_rate : 0;

            DB::beginTransaction();

            //update transaction
            $transaction->update($update_data);

            $transaction->purchase_investors()->delete();
            foreach ($purchase_investors as $row) {
                $transaction->purchase_investors()->create($row + ['business_id' => $business_id]);
            }

            //Update transaction payment status
            $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id);
            $transaction->payment_status = $payment_status;

            $purchases = $request->input('purchases');

            $delete_purchase_lines = $this->productUtil->createOrUpdatePurchaseLines($transaction, $purchases, $currency_details, $enable_product_editing, $before_status);
            $this->syncShippingAllocations($transaction, $request, $currency_details);

            //Update mapping of purchase & Sell.
            $this->transactionUtil->adjustMappingPurchaseSellAfterEditingPurchase($before_status, $transaction, $delete_purchase_lines);

            //Adjust stock over selling if found
            $this->productUtil->adjustStockOverSelling($transaction);

            $new_purchase_order_ids = $transaction->purchase_order_ids ?? [];
            $purchase_order_ids = array_merge($purchase_order_ids, $new_purchase_order_ids);
            if (! empty($purchase_order_ids)) {
                $this->transactionUtil->updatePurchaseOrderStatus($purchase_order_ids);
            }

            $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);

            PurchaseCreatedOrModified::dispatch($transaction);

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

        return redirect('purchases')->with('status', $output);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (! auth()->user()->can('purchase.delete')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            if (request()->ajax()) {
                $business_id = request()->session()->get('user.business_id');

                //Check if return exist then not allowed
                if ($this->transactionUtil->isReturnExist($id)) {
                    $output = [
                        'success' => false,
                        'msg' => __('lang_v1.return_exist'),
                    ];

                    return $output;
                }

                $transaction = Transaction::where('id', $id)
                                ->where('business_id', $business_id)
                                ->with(['purchase_lines'])
                                ->first();

                if ($transaction && \App\Models\PurchaseShippingPayment::where('transaction_id', $transaction->id)->exists()) {
                    return ['success' => false, 'msg' => 'Reverse shipping payments before deleting this purchase.'];
                }

                if ($transaction && $transaction->type == 'purchase' && \App\Models\SalesOrderReceiptAllocation::where('purchase_receipt_id', $transaction->id)->exists()) {
                    return ['success' => false, 'msg' => 'This receipt has Sales Order allocations. Release or reverse those allocations before deleting the receipt.'];
                }

                //Check if lot numbers from the purchase is selected in sale
                if (request()->session()->get('business.enable_lot_number') == 1 && $this->transactionUtil->isLotUsed($transaction)) {
                    $output = [
                        'success' => false,
                        'msg' => __('lang_v1.lot_numbers_are_used_in_sale'),
                    ];

                    return $output;
                }

                $delete_purchase_lines = $transaction->purchase_lines;
                DB::beginTransaction();

                $log_properities = [
                    'id' => $transaction->id,
                    'ref_no' => $transaction->ref_no,
                ];
                $this->transactionUtil->activityLog($transaction, 'purchase_deleted', $log_properities);

                $transaction_status = $transaction->status;
                if ($transaction_status != 'received') {
                    $transaction->delete();
                } else {
                    //Delete purchase lines first
                    $delete_purchase_line_ids = [];
                    foreach ($delete_purchase_lines as $purchase_line) {
                        $delete_purchase_line_ids[] = $purchase_line->id;
                        $this->productUtil->decreaseProductQuantity(
                            $purchase_line->product_id,
                            $purchase_line->variation_id,
                            $transaction->location_id,
                            $purchase_line->quantity
                        );
                    }
                    PurchaseLine::where('transaction_id', $transaction->id)
                                ->whereIn('id', $delete_purchase_line_ids)
                                ->delete();

                    //Update mapping of purchase & Sell.
                    $this->transactionUtil->adjustMappingPurchaseSellAfterEditingPurchase($transaction_status, $transaction, $delete_purchase_lines);
                }

                //Delete Transaction
                $transaction->delete();

                //Delete account transactions
                AccountTransaction::where('transaction_id', $id)->delete();

                PurchaseCreatedOrModified::dispatch($transaction, true);

                DB::commit();

                $output = ['success' => true,
                    'msg' => __('lang_v1.purchase_delete_success'),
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

    /**
     * Retrieves supliers list.
     *
     * @return \Illuminate\Http\Response
     */
    public function getSuppliers()
    {
        if (request()->ajax()) {
            $term = request()->q;
            if (empty($term)) {
                return json_encode([]);
            }

            $business_id = request()->session()->get('user.business_id');
            $user_id = request()->session()->get('user.id');

            $query = Contact::where('business_id', $business_id)
                            ->active();

            $suppliers = $query->where(function ($query) use ($term) {
                $query->where('name', 'like', '%'.$term.'%')
                                ->orWhere('supplier_business_name', 'like', '%'.$term.'%')
                                ->orWhere('contacts.contact_id', 'like', '%'.$term.'%');
            })
                        ->select(
                            'contacts.id',
                            DB::raw('IF(name="", supplier_business_name, name) as text'),
                            'supplier_business_name as business_name',
                            'contacts.mobile',
                            'contacts.address_line_1',
                            'contacts.address_line_2',
                            'contacts.city',
                            'contacts.state',
                            'contacts.country',
                            'contacts.zip_code',
                            'contacts.contact_id',
                            'contacts.pay_term_type',
                            'contacts.pay_term_number',
                            'contacts.balance'
                        )
                        ->onlySuppliers()
                        ->get();

            return json_encode($suppliers);
        }
    }

    /**
     * Retrieves products list.
     *
     * @return \Illuminate\Http\Response
     */
    public function getProducts()
    {
        if (request()->ajax()) {
            $term = request()->term;

            $check_enable_stock = true;
            if (isset(request()->check_enable_stock)) {
                $check_enable_stock = filter_var(request()->check_enable_stock, FILTER_VALIDATE_BOOLEAN);
            }

            $only_variations = false;
            if (isset(request()->only_variations)) {
                $only_variations = filter_var(request()->only_variations, FILTER_VALIDATE_BOOLEAN);
            }

            if (empty($term)) {
                return json_encode([]);
            }

            $business_id = request()->session()->get('user.business_id');
            $q = Product::leftJoin(
                'variations',
                'products.id',
                '=',
                'variations.product_id'
            )
                ->where(function ($query) use ($term) {
                    $query->where('products.name', 'like', '%'.$term.'%');
                    $query->orWhere('sku', 'like', '%'.$term.'%');
                    $query->orWhere('sub_sku', 'like', '%'.$term.'%');
                })
                ->active()
                ->where('business_id', $business_id)
                ->whereNull('variations.deleted_at')
                ->select(
                    'products.id as product_id',
                    'products.name',
                    'products.type',
                    // 'products.sku as sku',
                    'variations.id as variation_id',
                    'variations.name as variation',
                    'variations.sub_sku as sub_sku'
                )
                ->groupBy('variation_id');

            if ($check_enable_stock) {
                $q->where('enable_stock', 1);
            }
            if (! empty(request()->location_id)) {
                $q->ForLocation(request()->location_id);
            }
            $products = $q->get();

            $products_array = [];
            foreach ($products as $product) {
                $products_array[$product->product_id]['name'] = $product->name;
                $products_array[$product->product_id]['sku'] = $product->sub_sku;
                $products_array[$product->product_id]['type'] = $product->type;
                $products_array[$product->product_id]['variations'][]
                = [
                    'variation_id' => $product->variation_id,
                    'variation_name' => $product->variation,
                    'sub_sku' => $product->sub_sku,
                ];
            }

            $result = [];
            $i = 1;
            $no_of_records = $products->count();
            if (! empty($products_array)) {
                foreach ($products_array as $key => $value) {
                    if ($no_of_records > 1 && $value['type'] != 'single' && ! $only_variations) {
                        $result[] = ['id' => $i,
                            'text' => $value['name'].' - '.$value['sku'],
                            'variation_id' => 0,
                            'product_id' => $key,
                        ];
                    }
                    $name = $value['name'];
                    foreach ($value['variations'] as $variation) {
                        $text = $name;
                        if ($value['type'] == 'variable') {
                            $text = $text.' ('.$variation['variation_name'].')';
                        }
                        $i++;
                        $result[] = ['id' => $i,
                            'text' => $text.' - '.$variation['sub_sku'],
                            'product_id' => $key,
                            'variation_id' => $variation['variation_id'],
                        ];
                    }
                    $i++;
                }
            }

            return json_encode($result);
        }
    }

    /**
     * Retrieves products list.
     *
     * @return \Illuminate\Http\Response
     */
    public function getPurchaseEntryRow(Request $request)
    {
        if (request()->ajax()) {
            $product_id = $request->input('product_id');
            $variation_id = $request->input('variation_id');
            $business_id = request()->session()->get('user.business_id');
            $location_id = $request->input('location_id');
            $is_purchase_order = $request->has('is_purchase_order');
            $is_purchase_order_edit = $request->has('is_purchase_order_edit');
            $sales_order_line = null;
            if ($is_purchase_order && $request->filled('sales_order_id') && $request->filled('sales_order_line_id')) {
                $sales_order = Transaction::where('business_id', $business_id)
                    ->where('type', 'sales_order')
                    ->where('receipt_fulfillment_enabled', 1)
                    ->findOrFail($request->input('sales_order_id'));
                $sales_order_line = TransactionSellLine::where('transaction_id', $sales_order->id)
                    ->where('id', $request->input('sales_order_line_id'))
                    ->where('product_id', $product_id)
                    ->where('variation_id', $variation_id)
                    ->whereNull('parent_sell_line_id')
                    ->firstOrFail();
            }
            $supplier_id = $request->input('supplier_id');

            $hide_tax = 'hide';
            if ($request->session()->get('business.enable_inline_tax') == 1) {
                $hide_tax = '';
            }

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

            if (! empty($product_id)) {
                $row_count = $request->input('row_count');
                $product = Product::where('id', $product_id)
                                    ->with(['unit', 'second_unit'])
                                    ->first();

                $sub_units = $this->productUtil->getSubUnits($business_id, $product->unit->id, false, $product_id);

                $query = Variation::where('product_id', $product_id)
                                ->with([
                                    'product_variation',
                                    'variation_location_details' => function ($q) use ($location_id) {
                                        $q->where('location_id', $location_id);
                                    },
                                ]);
                if ($variation_id !== '0') {
                    $query->where('id', $variation_id);
                }

                $variations = $query->get();
                $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();

                $last_purchase_line = $this->getLastPurchaseLine($variation_id, $location_id, $supplier_id);

                return view('purchase.partials.purchase_entry_row')
                    ->with(compact(
                        'product',
                        'variations',
                        'row_count',
                        'variation_id',
                        'taxes',
                        'currency_details',
                        'hide_tax',
                        'sub_units',
                        'is_purchase_order',
                        'is_purchase_order_edit',
                        'sales_order_line',
                        'last_purchase_line'
                    ));
            }
        }
    }

    /**
     * Finds last purchase line of a variation for the supplier for a location
     */
    private function getLastPurchaseLine($variation_id, $location_id, $supplier_id = null)
    {
        $query = PurchaseLine::join('transactions as t', 'purchase_lines.transaction_id',
                        '=', 't.id')
                        ->where('t.location_id', $location_id)
                        ->where('t.type', 'purchase')
                        ->where('t.status', 'received')
                        ->where('purchase_lines.variation_id', $variation_id);

        if (! empty($supplier_id)) {
            $query = $query->where('t.contact_id', '=', $supplier_id);
        }
        $purchase_line = $query->orderBy('transaction_date', 'desc')
                            ->select('purchase_lines.*')
                            ->first();

        return $purchase_line;
    }

    public function importPurchaseProducts(Request $request)
    {
        try {
            $file = $request->file('file');

            $parsed_array = Excel::toArray([], $file);
            //Remove header row
            $imported_data = array_splice($parsed_array[0], 1);

            $business_id = $request->session()->get('user.business_id');
            $location_id = $request->input('location_id');
            $row_count = $request->input('row_count');

            $formatted_data = [];
            $row_index = 0;
            $error_msg = '';
            foreach ($imported_data as $key => $value) {
                $row_index = $key + 1;
                $temp_array = [];

                if (! empty($value[0])) {
                    $variation = Variation::where('sub_sku', trim($value[0]))
                                        ->with([
                                            'product_variation',
                                            'variation_location_details' => function ($q) use ($location_id) {
                                                $q->where('location_id', $location_id);
                                            },
                                        ])
                                        ->first();

                    $temp_array['variation'] = $variation;

                    if (empty($variation)) {
                        $error_msg = __('lang_v1.product_not_found_exception', ['row' => $row_index, 'sku' => $value[0]]);
                        break;
                    }

                    $product = Product::where('id', $variation->product_id)
                                    ->where('business_id', $business_id)
                                    ->with(['unit'])
                                    ->first();

                    if (empty($product)) {
                        $error_msg = __('lang_v1.product_not_found_exception', ['row' => $row_index, 'sku' => $value[0]]);
                        break;
                    }

                    $temp_array['product'] = $product;

                    $sub_units = $this->productUtil->getSubUnits($business_id, $product->unit->id, false, $product->id);

                    $temp_array['sub_units'] = $sub_units;
                } else {
                    $error_msg = __('lang_v1.product_not_found_exception', ['row' => $row_index, 'sku' => $value[0]]);
                    break;
                }

                if (! empty($value[0])) {
                    $temp_array['quantity'] = $value[1];
                } else {
                    $error_msg = __('lang_v1.quantity_required', ['row' => $row_index]);
                    break;
                }

                $temp_array['unit_cost_before_discount'] = ! empty($value[2]) ? $value[2] : $variation->default_purchase_price;
                $temp_array['discount_percent'] = ! empty($value[3]) ? $value[3] : 0;

                $tax_id = null;

                if (! empty($value[4])) {
                    $tax_name = trim($value[4]);
                    $tax = TaxRate::where('business_id', $business_id)
                                ->where('name', 'like', "%{$tax_name}%")
                                ->first();

                    $tax_id = $tax->id ?? $tax_id;
                }

                $temp_array['tax_id'] = $tax_id;
                $temp_array['lot_number'] = ! empty($value[5]) ? $value[5] : null;
                $temp_array['mfg_date'] = ! empty($value[6]) ? $this->productUtil->format_date($value[6]) : null;
                $temp_array['exp_date'] = ! empty($value[7]) ? $this->productUtil->format_date($value[7]) : null;

                $formatted_data[] = $temp_array;
            }

            if (! empty($error_msg)) {
                return [
                    'success' => false,
                    'msg' => $error_msg,
                ];
            }

            $hide_tax = 'hide';
            if ($request->session()->get('business.enable_inline_tax') == 1) {
                $hide_tax = '';
            }

            $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);

            $html = view('purchase.partials.imported_purchase_product_rows')
                        ->with(compact('formatted_data', 'taxes', 'currency_details', 'hide_tax', 'row_count'))->render();

            return [
                'success' => true,
                'msg' => __('lang_v.imported'),
                'html' => $html,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'msg' => $e->getMessage(),
            ];
        }
    }

    public function getPurchaseOrderLines($purchase_order_id)
    {
        $business_id = request()->session()->get('user.business_id');

        $purchase_order = Transaction::where('business_id', $business_id)
                        ->where('type', 'purchase_order')
                        ->with(['purchase_lines', 'purchase_lines.variations',
                            'purchase_lines.product', 'purchase_lines.product.unit', 'purchase_lines.variations.product_variation', ])
                        ->findOrFail($purchase_order_id);

        $taxes = TaxRate::where('business_id', $business_id)
                            ->ExcludeForTaxGroup()
                            ->get();

        $sub_units_array = [];
        foreach ($purchase_order->purchase_lines as $pl) {
            $sub_units_array[$pl->id] = $this->productUtil->getSubUnits($business_id, $pl->product->unit->id, false, $pl->product_id);
        }
        $hide_tax = request()->session()->get('business.enable_inline_tax') == 1 ? '' : 'hide';
        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);
        $row_count = request()->input('row_count');

        $html = view('purchase.partials.purchase_order_lines')
                ->with(compact(
                    'purchase_order',
                    'taxes',
                    'hide_tax',
                    'currency_details',
                    'row_count',
                    'sub_units_array'
                ))->render();

        return [
            'html' => $html,
            'po' => $purchase_order,
        ];
    }

    /**
     * Investor rows from the purchase form, skipping rows with no investor.
     *
     * @return array
     */
    private function purchaseInvestorRows(Request $request, $currency_details)
    {
        return collect($request->input('investors', []))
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
    }

    /**
     * Sell drafts (the same set as the Drafts list), labelled for the purchase
     * form's dropdown. The draft a purchase was saved with stays selectable on
     * edit even after it has been converted to a sale.
     *
     * @param  int  $business_id
     * @param  int|null  $selected_id
     * @return array
     */
    private function quotationsDropdown($business_id, $selected_id = null)
    {
        $query = Transaction::leftJoin('contacts as c', 'transactions.contact_id', '=', 'c.id')
            ->where('transactions.business_id', $business_id)
            ->whereIn('transactions.type', ['sell', 'sales_order']);

        $query->where(function ($q) use ($selected_id) {
            $q->where(function ($sources) {
                $sources->where(function ($drafts) {
                    $drafts->where('transactions.type', 'sell')
                        ->where('transactions.status', 'draft')
                        ->where(function ($sub) {
                            $sub->whereNull('transactions.sub_status')
                                ->orWhere('transactions.sub_status', '!=', 'quotation');
                        });

                    $permitted_locations = auth()->user()->permitted_locations();
                    if ($permitted_locations != 'all') {
                        $drafts->whereIn('transactions.location_id', $permitted_locations);
                    }

                    if (! auth()->user()->can('draft.view_all') && auth()->user()->can('draft.view_own')) {
                        $drafts->where('transactions.created_by', auth()->id());
                    }
                })->orWhere(function ($orders) {
                    $orders->where('transactions.type', 'sales_order')
                        ->where('transactions.status', 'ordered');

                    $permitted_locations = auth()->user()->permitted_locations();
                    if ($permitted_locations != 'all') {
                        $orders->whereIn('transactions.location_id', $permitted_locations);
                    }
                });
            });

            if (! empty($selected_id)) {
                $q->orWhere('transactions.id', $selected_id);
            }
        });

        return $query->select(
            'transactions.id',
            'transactions.type',
            'transactions.invoice_no',
            'transactions.transaction_date',
            DB::raw("COALESCE(NULLIF(TRIM(c.supplier_business_name), ''), c.name) as contact_name")
        )
            ->orderBy('transactions.transaction_date', 'desc')
            ->get()
            ->mapWithKeys(function ($quotation) {
                $label = ($quotation->type === 'sales_order' ? 'Sales Order: ' : 'Draft: ').$quotation->invoice_no;
                if (! empty($quotation->contact_name)) {
                    $label .= ' - '.$quotation->contact_name;
                }

                return [$quotation->id => $label];
            })
            ->toArray();
    }

    /**
     * Builds purchase entry rows from the line items of a sell quotation, so a
     * purchase can be raised for the stock a customer quote needs.
     *
     * @param  int  $quotation_id
     * @return array
     */
    public function getQuotationLines($quotation_id)
    {
        if (! auth()->user()->can('purchase.create') && ! auth()->user()->can('purchase.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $quotation = Transaction::where('business_id', $business_id)
            ->whereIn('type', ['sell', 'sales_order'])
            ->with([
                'sell_lines',
                'sell_lines.product',
                'sell_lines.product.unit',
                'sell_lines.variations',
                'sell_lines.variations.product_variation',
            ])
            ->findOrFail($quotation_id);

        $taxes = TaxRate::where('business_id', $business_id)
            ->ExcludeForTaxGroup()
            ->get();

        // A quotation may reference a product whose unit was since removed, so
        // only lines that still resolve to a product are offered.
        $sell_lines = $quotation->sell_lines->filter(function ($line) {
            return ! empty($line->product) && ! empty($line->product->unit) && ! empty($line->variations);
        });

        $sub_units_array = [];
        foreach ($sell_lines as $line) {
            $sub_units_array[$line->id] = $this->productUtil->getSubUnits($business_id, $line->product->unit->id, false, $line->product_id);
        }

        $hide_tax = request()->session()->get('business.enable_inline_tax') == 1 ? '' : 'hide';
        $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);
        $row_count = request()->input('row_count', 0);

        $html = view('purchase.partials.quotation_lines')
            ->with(compact(
                'sell_lines',
                'taxes',
                'hide_tax',
                'currency_details',
                'row_count',
                'sub_units_array'
            ))->render();

        $contact = $quotation->contact;
        $company_name = $contact ? (trim((string) $contact->supplier_business_name) ?: $contact->name) : '';

        //The sell custom field labelled "PO" carries the client's PO number.
        $sell_labels = json_decode(session('business.custom_labels'), true)['sell'] ?? [];
        $po_field = collect([1, 2, 3, 4, 5, 6])->first(function ($n) use ($sell_labels) {
            return preg_match('/\bp\.?\s?o\b/i', $sell_labels['custom_field_'.$n] ?? '');
        });

        return [
            'html' => $html,
            'quotation' => $quotation,
            'company_name' => $company_name,
            'client_po' => $po_field ? (string) $quotation->{'custom_field_'.$po_field} : '',
        ];
    }

    /**
     * Checks if ref_number and supplier combination already exists.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function checkRefNumber(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $contact_id = $request->input('contact_id');
        $ref_no = $request->input('ref_no');
        $purchase_id = $request->input('purchase_id');

        $count = 0;
        if (! empty($contact_id) && ! empty($ref_no)) {
            //check in transactions table
            $query = Transaction::where('business_id', $business_id)
                            ->where('ref_no', $ref_no)
                            ->where('contact_id', $contact_id);
            if (! empty($purchase_id)) {
                $query->where('id', '!=', $purchase_id);
            }
            $count = $query->count();
        }
        if ($count == 0) {
            echo 'true';
            exit;
        } else {
            echo 'false';
            exit;
        }
    }

    /**
     * Checks if ref_number and supplier combination already exists.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function printInvoice($id)
    {
        try {
            $business_id = request()->session()->get('user.business_id');
            $taxes = TaxRate::where('business_id', $business_id)
                                ->pluck('name', 'id');
            $purchase = Transaction::where('business_id', $business_id)
                                    ->where('id', $id)
                                    ->with(
                                        'contact',
                                        'purchase_lines',
                                        'purchase_lines.product',
                                        'purchase_lines.variations',
                                        'purchase_lines.variations.product_variation',
                                        'location',
                                        'payment_lines'
                                    )
                                    ->first();
            $payment_methods = $this->productUtil->payment_types(null, false, $business_id);

            //Purchase orders
            $purchase_order_nos = '';
            $purchase_order_dates = '';
            if (! empty($purchase->purchase_order_ids)) {
                $purchase_orders = Transaction::find($purchase->purchase_order_ids);

                $purchase_order_nos = implode(', ', $purchase_orders->pluck('ref_no')->toArray());
                $order_dates = [];
                foreach ($purchase_orders as $purchase_order) {
                    $order_dates[] = $this->transactionUtil->format_date($purchase_order->transaction_date, true);
                }
                $purchase_order_dates = implode(', ', $order_dates);
            }

            $output = ['success' => 1, 'receipt' => [], 'print_title' => $purchase->ref_no];
            $output['receipt']['html_content'] = view('purchase.partials.show_details', compact('taxes', 'purchase', 'payment_methods', 'purchase_order_nos', 'purchase_order_dates'))->render();
        } catch (\Exception $e) {
            \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());

            $output = ['success' => 0,
                'msg' => __('messages.something_went_wrong'),
            ];
        }

        return $output;
    }

    /**
     * Update purchase status.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    public function updateStatus(Request $request)
    {
        if (! auth()->user()->can('purchase.update') && ! auth()->user()->can('purchase.update_status')) {
            abort(403, 'Unauthorized action.');
        }
        //Check if the transaction can be edited or not.
        $edit_days = request()->session()->get('business.transaction_edit_days');
        if (! $this->transactionUtil->canBeEdited($request->input('purchase_id'), $edit_days)) {
            return ['success' => 0,
                'msg' => __('messages.transaction_edit_not_allowed', ['days' => $edit_days]), ];
        }

        try {
            $business_id = request()->session()->get('user.business_id');

            $transaction = Transaction::where('business_id', $business_id)
                                ->where('type', 'purchase')
                                ->with(['purchase_lines'])
                                ->findOrFail($request->input('purchase_id'));

            $before_status = $transaction->status;

            $update_data['status'] = $request->input('status');

            DB::beginTransaction();

            //update transaction
            $transaction->update($update_data);

            $currency_details = $this->transactionUtil->purchaseCurrencyDetails($business_id);
            foreach ($transaction->purchase_lines as $purchase_line) {
                $this->productUtil->updateProductStock($before_status, $transaction, $purchase_line->product_id, $purchase_line->variation_id, $purchase_line->quantity, $purchase_line->quantity, $currency_details);
            }

            //Update mapping of purchase & Sell.
            $this->transactionUtil->adjustMappingPurchaseSellAfterEditingPurchase($before_status, $transaction, null);

            //Adjust stock over selling if found
            $this->productUtil->adjustStockOverSelling($transaction);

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
        }

        return $output;
    }
}
